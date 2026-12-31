<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Search / filter / sort for the product (stock) list, shared by the
 * paginated list endpoint and the CSV export so an export always
 * covers exactly the filtered rows the list is showing.
 *
 * The caller scopes the query to one store (owner or manager) or to
 * all of the owner's stores first; this class only adds the list
 * filters on top and never widens that scope. Relation lookups bypass
 * TenantScope and constrain by owner_id explicitly, because the
 * owner "All Stores" list has no single tenant store context.
 */
final class ProductListQuery
{
    /**
     * Whitelisted sort keys (frontend values). User input is only ever
     * a map key here, never passed to orderBy directly.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const SORTS = [
        'default' => ['name', 'asc'],
        'name-asc' => ['name', 'asc'],
        'name' => ['name', 'asc'],
        'name-desc' => ['name', 'desc'],
        '-name' => ['name', 'desc'],
        'price-asc' => ['sale_price', 'asc'],
        'sale_price' => ['sale_price', 'asc'],
        'price-desc' => ['sale_price', 'desc'],
        '-sale_price' => ['sale_price', 'desc'],
    ];

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public static function apply(Builder $query, Request $request, string $ownerId): Builder
    {
        $supplier = trim((string) $request->query('supplier', ''));
        if ($supplier === 'No Supplier') {
            $query->where(static function (Builder $q): void {
                $q->whereNull('supplier_name')->orWhere('supplier_name', '');
            });
        } elseif ($supplier !== '') {
            $query->where('supplier_name', $supplier);
        }

        $brandId = trim((string) $request->query('brand_id', ''));
        if ($brandId !== '') {
            // Brands are owner-wide, so the same brand_id filters stock
            // in every store of the owner; a brand of another owner
            // simply matches no products in this scope.
            $query->where('brand_id', $brandId);
        }

        $brand = trim((string) $request->query('brand', ''));
        if ($brand === 'No Brand') {
            $query->whereDoesntHave('brand', static fn (Builder $q): Builder => $q->where('owner_id', $ownerId));
        } elseif ($brand !== '') {
            $query->whereHas('brand', static fn (Builder $q): Builder => $q
                ->where('owner_id', $ownerId)
                ->where('name', $brand));
        }

        $categoryId = trim((string) $request->query('category_id', ''));
        if ($categoryId !== '') {
            $query->where('category_id', $categoryId);
        }

        $category = trim((string) $request->query('category', ''));
        if ($category === 'No Category') {
            $query->whereDoesntHave('category', static fn (Builder $q): Builder => $q
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $ownerId));
        } elseif ($category !== '') {
            $query->whereHas('category', static fn (Builder $q): Builder => $q
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $ownerId)
                ->where('name', $category));
        }

        $search = ListPagination::searchTerm($request);
        if ($search !== '') {
            $pattern = ListPagination::likePattern($search);
            $query->where(static function (Builder $q) use ($pattern, $ownerId): void {
                $q->where('name', 'like', $pattern)
                    ->orWhere('supplier_name', 'like', $pattern)
                    ->orWhereHas('brand', static fn (Builder $b): Builder => $b
                        ->where('owner_id', $ownerId)
                        ->where('name', 'like', $pattern))
                    ->orWhereHas('category', static fn (Builder $c): Builder => $c
                        ->withoutGlobalScope(TenantScope::class)
                        ->where('owner_id', $ownerId)
                        ->where('name', 'like', $pattern))
                    ->orWhereHas('store', static fn (Builder $s): Builder => $s
                        ->where('owner_id', $ownerId)
                        ->where('name', 'like', $pattern))
                    ->orWhereHas('variants', static fn (Builder $v): Builder => $v
                        ->withoutGlobalScope(TenantScope::class)
                        ->where('owner_id', $ownerId)
                        ->where(static function (Builder $w) use ($pattern): void {
                            $w->where('name', 'like', $pattern)
                                ->orWhere('sku', 'like', $pattern)
                                ->orWhere('imei', 'like', $pattern)
                                ->orWhere('serial', 'like', $pattern);
                        }))
                    ->orWhereHas('serializedUnits', static fn (Builder $u): Builder => $u
                        ->withoutGlobalScope(TenantScope::class)
                        ->where('owner_id', $ownerId)
                        ->where(static function (Builder $w) use ($pattern): void {
                            $w->where('imei', 'like', $pattern)
                                ->orWhere('serial', 'like', $pattern);
                        }))
                    ->orWhereHas('barcodes', static fn (Builder $bc): Builder => $bc
                        ->withoutGlobalScope(TenantScope::class)
                        ->where('owner_id', $ownerId)
                        ->where('code', 'like', $pattern));
            });
        }

        $sort = self::SORTS[trim((string) $request->query('sort', 'default'))] ?? self::SORTS['default'];
        $query->orderBy($sort[0], $sort[1]);
        if ($sort[0] !== 'name') {
            $query->orderBy('name');
        }
        // Stable tie-breaker so pages never repeat or skip rows when
        // names/prices repeat across stores.
        $query->orderBy('id');

        return $query;
    }
}
