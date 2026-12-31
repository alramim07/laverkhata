<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\AuditLogger;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Owner;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateProduct
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handle(Owner $owner, Store $store, array $data): Product
    {
        $this->assertStoreOwnership($owner, $store);

        return DB::transaction(function () use ($owner, $store, $data): Product {
            $category = Category::query()->where('store_id', $store->id)->findOrFail($data['category_id']);
            // Brands are owner-wide: the brand must belong to the product's
            // owner, but it may have been created from any of their stores.
            $brand = Brand::query()->forOwner((string) $owner->id)->findOrFail($data['brand_id']);

            $this->assertStoreMatch($category->store_id, $store->id);

            $imei = $this->nullableString($data['imei'] ?? null);
            $serial = $this->nullableString($data['serial'] ?? null);
            $barcode = $this->nullableString($data['barcode'] ?? null);

            $this->assertUniqueImei($store, $imei);
            $this->assertUniqueSerial($store, $serial);

            $product = Product::query()->create([
                'owner_id' => $owner->id,
                'store_id' => $store->id,
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'name' => trim((string) $data['name']),
                'supplier_name' => $this->nullableString($data['supplier_name'] ?? null),
                'purchase_price' => (string) $data['purchase_price'],
                'sale_price' => (string) $data['sale_price'],
                'serialization_policy' => (string) ($data['serialization_policy'] ?? 'none'),
                'low_stock_threshold' => (int) ($data['low_stock_threshold'] ?? 0),
            ]);

            $variant = null;
            $variantName = $this->nullableString($data['variant_name'] ?? null);
            if ($variantName !== null || $imei !== null || $serial !== null) {
                $variant = ProductVariant::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                    'name' => $variantName ?? $product->name,
                    'sku' => $this->nullableString($data['sku'] ?? null),
                    'imei' => $imei,
                    'serial' => $serial,
                    'purchase_price' => isset($data['purchase_price']) ? (string) $data['purchase_price'] : null,
                    'sale_price' => isset($data['sale_price']) ? (string) $data['sale_price'] : null,
                ]);
            }

            if ($barcode !== null) {
                ProductBarcode::query()->create([
                    'owner_id' => $owner->id,
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'code' => $barcode,
                ]);
            }

            $this->auditLogger->record('product.created', 'product', $product->id, null, [
                'name' => $product->name,
                'store_id' => $store->id,
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'barcode' => $barcode,
                'imei' => $imei,
                'serial' => $serial,
            ]);

            return $product->load(['brand', 'category', 'variants', 'barcodes']);
        });
    }

    private function assertStoreOwnership(Owner $owner, Store $store): void
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }
    }

    private function assertStoreMatch(string $recordStoreId, string $storeId): void
    {
        if ($recordStoreId !== $storeId) {
            throw new AuthorizationException('Record does not belong to this store.');
        }
    }

    private function assertUniqueImei(Store $store, ?string $imei): void
    {
        if ($imei === null) {
            return;
        }

        $exists = ProductVariant::query()->where('store_id', $store->id)->where('imei', $imei)->exists();
        if ($exists) {
            throw ValidationException::withMessages(['imei' => ['This IMEI is already assigned in this store.']]);
        }
    }

    private function assertUniqueSerial(Store $store, ?string $serial): void
    {
        if ($serial === null) {
            return;
        }

        $exists = ProductVariant::query()->where('store_id', $store->id)->where('serial', $serial)->exists();
        if ($exists) {
            throw ValidationException::withMessages(['serial' => ['This serial is already assigned in this store.']]);
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
