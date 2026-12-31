<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateProduct;
use App\Contracts\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Services\BarcodeResolver;
use App\Support\ListPagination;
use App\Support\ProductListQuery;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProductController extends Controller
{
    public function __construct(
        private readonly CreateProduct $createProduct,
        private readonly BarcodeResolver $barcodeResolver,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * Paginated stock list.
     *
     * Query: store_id (one store, or "all" for the owner across all
     * their stores), page, per_page (default 25, max 100), search,
     * brand / brand_id, category / category_id, supplier, sort
     * (default|name-asc|name-desc|price-asc|price-desc), and
     * include_filter_options=1 for the stock-list dropdown values.
     *
     * Response rows keep their previous shape; `meta` carries the
     * filtered total and `meta.total_all` the unfiltered total in the
     * same store scope. Callers that need a lookup list (invoice
     * product search) pass search + a small per_page instead of
     * loading every product.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);

        $storeId = trim((string) $request->query('store_id', ''));
        $user = $request->user();

        if ($storeId === 'all') {
            // Cross-store stock is owner (super admin) only; a manager
            // is always locked to their own store below.
            if (! $user instanceof Owner) {
                abort(403);
            }
            TenantContext::clear();
            $ownerId = $user->id;
            $storeIds = Store::query()->where('owner_id', $ownerId)->pluck('id')->all();
            $scope = static fn () => Product::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $ownerId)
                ->whereIn('store_id', $storeIds);
        } else {
            $store = $this->resolveOwnedStore($request);
            TenantContext::set($store);
            $ownerId = $store->owner_id;
            $scope = static fn () => Product::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('owner_id', $ownerId)
                ->where('store_id', $store->id);
        }

        $page = ListPagination::page($request);
        $perPage = ListPagination::perPage($request);

        $filtered = ProductListQuery::apply($scope(), $request, $ownerId);
        $total = (clone $filtered)->count();

        $products = $filtered
            ->with([
                'brand' => static fn ($q) => $q->where('owner_id', $ownerId)->select(['id', 'name']),
                'category' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                    ->where('owner_id', $ownerId)->select(['id', 'name']),
                'store:id,name,slug',
                'stockBalance' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                    ->where('owner_id', $ownerId),
                'variants' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                    ->where('owner_id', $ownerId)
                    ->select(['id', 'product_id', 'name', 'sku', 'imei', 'serial']),
                'serializedUnits' => static fn ($q) => $q->withoutGlobalScope(TenantScope::class)
                    ->where('owner_id', $ownerId)
                    ->select(['id', 'product_id', 'imei', 'serial', 'status']),
            ])
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Product $product): array => $this->serializeProduct($request, $product))
            ->values();

        $meta = ListPagination::meta($total, $page, $perPage, $products->count());
        $meta['total_all'] = $scope()->count();

        $payload = ['data' => $products, 'meta' => $meta];

        if ($request->boolean('include_filter_options')) {
            $payload['filter_options'] = [
                'suppliers' => $scope()
                    ->whereNotNull('supplier_name')
                    ->where('supplier_name', '!=', '')
                    ->distinct()
                    ->orderBy('supplier_name')
                    ->pluck('supplier_name')
                    ->values(),
                'has_no_brand' => $scope()->whereDoesntHave(
                    'brand',
                    static fn ($q) => $q->where('owner_id', $ownerId),
                )->exists(),
                'has_no_category' => $scope()->whereDoesntHave(
                    'category',
                    static fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('owner_id', $ownerId),
                )->exists(),
                'has_no_supplier' => $scope()->where(static function ($q): void {
                    $q->whereNull('supplier_name')->orWhere('supplier_name', '');
                })->exists(),
            ];
        }

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'category_id' => ['required', 'string'],
            'brand_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'serialization_policy' => ['nullable', 'string', 'in:none,serialized'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'imei' => ['nullable', 'string', 'max:255'],
            'serial' => ['nullable', 'string', 'max:255'],
            'variant_name' => ['nullable', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:255'],
        ], [], [
            'sale_price' => 'MRP',
        ]);

        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->where('owner_id', $owner->id)->findOrFail($validated['store_id']);
        TenantContext::set($store);

        $product = $this->createProduct->handle($owner, $store, $validated);

        return response()->json(['data' => $this->serializeProduct($request, $product)], 201);
    }

    public function resolveBarcode(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'code' => ['required', 'string', 'max:255'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        return response()->json($this->barcodeResolver->resolve($validated['code'], $store));
    }

    public function destroy(Request $request, string $product): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        // Owner can delete in any of their stores; a manager only in their own store.
        $store = $this->resolveOwnedStore($request);
        $item = Product::query()->withoutGlobalScopes()->where('store_id', $store->id)->findOrFail($product);

        $user = $request->user();
        $item->update([
            'deletion_remarks' => trim($validated['remarks']),
            'deleted_by_name' => $user?->name ?? 'Unknown',
            'deleted_by_role' => $user instanceof Manager ? 'manager' : 'owner',
        ]);
        $item->delete();

        $this->auditLogger->record('product.deleted', 'product', $item->id, ['name' => $item->name], [
            'store_id' => $store->id,
            'remarks' => trim($validated['remarks']),
            'deleted_by' => $user?->name,
            'deleted_by_role' => $user instanceof Manager ? 'manager' : 'owner',
        ]);

        return response()->json(['message' => 'Product deleted.']);
    }

    /** Super admin: deleted products across all their stores (or one store). */
    public function deletedIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        $storeId = (string) $request->query('store_id', '');
        $query = Product::onlyTrashed()
            ->withoutGlobalScopes()
            ->where('owner_id', $user->id)
            ->with(['brand:id,name', 'category:id,name', 'store:id,name,slug', 'stockBalance', 'variants:id,product_id,name,sku,imei,serial', 'serializedUnits:id,product_id,imei,serial,status'])
            ->orderByDesc('deleted_at');

        if ($storeId !== '' && $storeId !== 'all') {
            $store = Store::query()->where('owner_id', $user->id)->findOrFail($storeId);
            $query->where('store_id', $store->id);
        }

        $products = $query->get()
            ->map(fn (Product $product): array => $this->serializeProduct($request, $product))
            ->values();

        return response()->json(['data' => $products]);
    }

    public function restore(Request $request, string $product): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        $item = Product::onlyTrashed()
            ->withoutGlobalScopes()
            ->where('owner_id', $user->id)
            ->findOrFail($product);

        $item->restore();
        $item->update([
            'deletion_remarks' => null,
            'deleted_by_name' => null,
            'deleted_by_role' => null,
        ]);

        $this->auditLogger->record('product.restored', 'product', $item->id, null, [
            'name' => $item->name,
            'store_id' => $item->store_id,
        ]);

        return response()->json(['message' => 'Product restored.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeProduct(Request $request, Product $product): array
    {
        $user = $request->user();
        $canViewCost = $user !== null && $user->can('viewCost', $product);

        $variant = $product->relationLoaded('variants') ? $product->variants->first() : null;
        $unit = $product->relationLoaded('serializedUnits') ? ($product->serializedUnits->firstWhere('status', 'in_stock') ?? $product->serializedUnits->first()) : null;
        $stockQuantity = $product->relationLoaded('stockBalance') && $product->stockBalance !== null
            ? (float) $product->stockBalance->quantity_on_hand
            : 0;

        return [
            'id' => $product->id,
            'store_id' => $product->store_id,
            'store_name' => $product->relationLoaded('store') ? $product->store?->name : null,
            'store_slug' => $product->relationLoaded('store') ? $product->store?->slug : null,
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'category_name' => $product->category?->name,
            'brand_name' => $product->brand?->name,
            'brand' => $product->brand ? ['id' => $product->brand->id, 'name' => $product->brand->name] : null,
            'category' => $product->category ? ['id' => $product->category->id, 'name' => $product->category->name] : null,
            'name' => $product->name,
            'supplier_name' => $product->supplier_name,
            'sku' => $variant?->sku,
            'imei' => $variant?->imei ?? $unit?->imei,
            'serial' => $variant?->serial ?? $unit?->serial,
            'variant_name' => $variant?->name,
            'purchase_price' => $canViewCost ? $product->purchase_price : null,
            'cost_price' => $canViewCost ? $product->purchase_price : null,
            'sale_price' => $product->sale_price,
            'selling_price' => $product->sale_price,
            'stock_quantity' => $stockQuantity == (int) $stockQuantity ? (int) $stockQuantity : $stockQuantity,
            'serialization_policy' => $product->serialization_policy,
            'low_stock_threshold' => $product->low_stock_threshold,
            'deletion_remarks' => $product->deletion_remarks,
            'deleted_by_name' => $product->deleted_by_name,
            'deleted_by_role' => $product->deleted_by_role,
            'deleted_at' => $product->deleted_at?->toIso8601String(),
        ];
    }

    private function resolveOwnedStore(Request $request, ?string $storeId = null): Store
    {
        $storeId = $storeId ?? (string) $request->query('store_id', $request->input('store_id', ''));
        abort_if($storeId === '', 422, 'store_id is required.');

        $user = $request->user();
        if ($user instanceof Owner) {
            $store = Store::query()->find($storeId);
            if ($store === null || $store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }

        $store = Store::query()->find($storeId);
        if ($store === null || (string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }
}
