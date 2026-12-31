<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Product;
use App\Support\ProductListQuery;
use App\Tenancy\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Product CSV export.
 *
 * Default keeps the legacy paged behaviour (100 rows for `page`).
 * With $all = true it exports every row matching the same
 * search/filter/sort parameters as the stock list, across the given
 * store scope (one store, or all of the owner's stores with a
 * store_name column appended).
 */
final class ProductExport implements FromCollection, WithHeadings
{
    /**
     * @param  array<int, string>  $storeIds
     */
    public function __construct(
        private readonly array $storeIds,
        private readonly string $ownerId,
        private readonly bool $includeCost,
        private readonly int $page = 1,
        private readonly bool $all = false,
        private readonly ?Request $filters = null,
        private readonly bool $includeStore = false,
    ) {
    }

    public function collection(): Collection
    {
        $query = Product::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('owner_id', $this->ownerId)
            ->whereIn('store_id', $this->storeIds)
            ->with([
                'category' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                    ->where('owner_id', $this->ownerId)->select(['id', 'name']),
                'brand' => fn ($q) => $q->where('owner_id', $this->ownerId)->select(['id', 'name']),
                'store:id,name',
            ]);

        if ($this->filters !== null) {
            ProductListQuery::apply($query, $this->filters, $this->ownerId);
        } else {
            $query->orderBy('name')->orderBy('id');
        }

        if (! $this->all) {
            $query->forPage(max(1, $this->page), 100);
        }

        return $query->get()->map(function (Product $product): array {
            $row = [
                'name' => $product->name,
                'category_id' => $product->category_id,
                'category_name' => $product->category?->name,
                'brand_id' => $product->brand_id,
                'brand_name' => $product->brand?->name,
            ];

            if ($this->includeCost) {
                $row['purchase_price'] = $product->purchase_price;
            }

            $row['sale_price'] = $product->sale_price;
            $row['serialization_policy'] = $product->serialization_policy;
            $row['low_stock_threshold'] = $product->low_stock_threshold;

            if ($this->includeStore) {
                $row['store_name'] = $product->store?->name;
            }

            return $row;
        });
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        $headings = [
            'name',
            'category_id',
            'category_name',
            'brand_id',
            'brand_name',
        ];

        if ($this->includeCost) {
            $headings[] = 'purchase_price';
        }

        $headings[] = 'sale_price';
        $headings[] = 'serialization_policy';
        $headings[] = 'low_stock_threshold';

        if ($this->includeStore) {
            $headings[] = 'store_name';
        }

        return $headings;
    }
}
