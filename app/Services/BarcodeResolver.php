<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductBarcode;
use App\Models\Store;

final class BarcodeResolver
{
    /**
     * @return array{candidates: array<int, array<string, mixed>>, requires_choice: bool}
     */
    public function resolve(string $code, Store $store): array
    {
        $candidates = ProductBarcode::query()
            ->where('store_id', $store->id)
            ->where('code', $code)
            ->with(['product.brand', 'product.category', 'variant'])
            ->get()
            ->map(static function (ProductBarcode $barcode): array {
                $product = $barcode->product;

                return [
                    'barcode_id' => $barcode->id,
                    'product_id' => $product?->id,
                    'product_name' => $product?->name,
                    'brand_id' => $product?->brand_id,
                    'brand_name' => $product?->brand?->name,
                    'category_name' => $product?->category?->name,
                    'variant_id' => $barcode->product_variant_id,
                    'variant_name' => $barcode->variant?->name,
                    'sale_price' => $product?->sale_price,
                ];
            })
            ->unique('product_id')
            ->values()
            ->all();

        return [
            'candidates' => $candidates,
            'requires_choice' => count($candidates) > 1,
        ];
    }
}
