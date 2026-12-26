<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateProduct;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Store;
use App\Services\BarcodeResolver;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProductController extends Controller
{
    public function __construct(
        private readonly CreateProduct $createProduct,
        private readonly BarcodeResolver $barcodeResolver,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Product::class);
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $products = Product::query()
            ->with(['brand:id,name', 'category:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product): array => $this->serializeProduct($request, $product))
            ->values();

        return response()->json(['data' => $products]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Product::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'category_id' => ['required', 'string'],
            'brand_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'serialization_policy' => ['nullable', 'string', 'in:none,serialized'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'imei' => ['nullable', 'string', 'max:255'],
            'serial' => ['nullable', 'string', 'max:255'],
            'variant_name' => ['nullable', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:255'],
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
        $store = $this->resolveOwnedStore($request);
        $item = Product::query()->withoutGlobalScopes()->where('store_id', $store->id)->findOrFail($product);
        $this->authorize('delete', $item);
        $item->delete();

        return response()->json(['message' => 'Product deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeProduct(Request $request, Product $product): array
    {
        $user = $request->user();
        $canViewCost = $user !== null && $user->can('viewCost', $product);

        return [
            'id' => $product->id,
            'store_id' => $product->store_id,
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'category_name' => $product->category?->name,
            'brand_name' => $product->brand?->name,
            'name' => $product->name,
            'purchase_price' => $canViewCost ? $product->purchase_price : null,
            'sale_price' => $product->sale_price,
            'serialization_policy' => $product->serialization_policy,
            'low_stock_threshold' => $product->low_stock_threshold,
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
