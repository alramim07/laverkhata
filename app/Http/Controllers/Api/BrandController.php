<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\ManageBrand;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class BrandController extends Controller
{
    public function __construct(private readonly ManageBrand $brands)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Brand::class);
        $store = $this->resolveOwnedStore($request);

        TenantContext::set($store);

        $brands = Brand::query()
            ->withCount('products')
            ->withCount(['products as categories_count' => static function ($query): void {
                $query->whereNotNull('category_id')->distinct()->select('category_id');
            }])
            ->orderBy('name')
            ->get()
            ->map(static fn (Brand $brand): array => [
                'id' => $brand->id,
                'name' => $brand->name,
                'status' => $brand->status,
                'products_count' => (int) $brand->products_count,
                'total_products' => (int) $brand->products_count,
                'total_quantity' => 0,
                'categories_count' => (int) $brand->categories_count,
                'category_count' => (int) $brand->categories_count,
            ])
            ->values();

        return response()->json(['data' => $brands]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Brand::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->where('owner_id', $owner->id)->findOrFail($validated['store_id']);

        TenantContext::set($store);
        $brand = $this->brands->create($owner, $store, $validated['name']);

        return response()->json(['data' => [
            'id' => $brand->id,
            'name' => $brand->name,
            'status' => $brand->status,
        ]], 201);
    }

    public function destroy(Request $request, string $brand): JsonResponse
    {
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $record = Brand::query()->findOrFail($brand);
        $this->authorize('delete', $record);

        /** @var Owner $owner */
        $owner = $request->user();

        try {
            $this->brands->archive($owner, $record);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'code' => $exception->getMessage(),
                'message' => 'Brand cannot be archived while products reference it.',
            ], 409);
        }

        return response()->json(['status' => 'archived']);
    }

    private function resolveOwnedStore(Request $request): Store
    {
        $storeId = (string) $request->query('store_id', $request->input('store_id', ''));
        abort_if($storeId === '', 422, 'store_id is required.');

        $user = $request->user();
        $store = Store::query()->find($storeId);
        if ($user instanceof Manager) {
            if ($store === null || (string) $user->store_id !== (string) $store->id) {
                abort(403);
            }

            return $store;
        }
        if (! $user instanceof Owner || $store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }
}
