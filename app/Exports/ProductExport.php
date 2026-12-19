<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Product;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

final class ProductExport implements FromCollection, WithHeadings
{
    public function __construct(
        private readonly string $storeId,
        private readonly bool $includeCost,
        private readonly int $page = 1,
    ) {
    }

    public function collection(): Collection
    {
        $page = max(1, $this->page);

        return Product::query()
            ->where('store_id', $this->storeId)
            ->with(['category:id,name', 'brand:id,name'])
            ->orderBy('name')
            ->forPage($page, 100)
            ->get()
            ->map(function (Product $product): array {
                $row = [
                    'name' => $product->name,
                    'category_id' => $product->category_id,
                    'category_name' => $product->category?->name,
                    'brand_id' => $product->brand_id,
                    'brand_name' => $product->brand?->name,
                    'sale_price' => $product->sale_price,
                    'serialization_policy' => $product->serialization_policy,
                    'low_stock_threshold' => $product->low_stock_threshold,
                ];

                if ($this->includeCost) {
                    $row = [
                        'name' => $product->name,
                        'category_id' => $product->category_id,
                        'category_name' => $product->category?->name,
                        'brand_id' => $product->brand_id,
                        'brand_name' => $product->brand?->name,
                        'purchase_price' => $product->purchase_price,
                        'sale_price' => $product->sale_price,
                        'serialization_policy' => $product->serialization_policy,
                        'low_stock_threshold' => $product->low_stock_threshold,
                    ];
                }

                return $row;
            });
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        if ($this->includeCost) {
            return [
                'name',
                'category_id',
                'category_name',
                'brand_id',
                'brand_name',
                'purchase_price',
                'sale_price',
                'serialization_policy',
                'low_stock_threshold',
            ];
        }

        return [
            'name',
            'category_id',
            'category_name',
            'brand_id',
            'brand_name',
            'sale_price',
            'serialization_policy',
            'low_stock_threshold',
        ];
    }
}
