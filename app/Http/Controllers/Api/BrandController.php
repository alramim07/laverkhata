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
use Illuminate\Validation\ValidationException;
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

        // Do not use withCount() with distinct()->select('category_id') here:
        // Laravel turns withCount into a count(*) aggregate subquery, so that
        // combination produces invalid SQL, the request fails with a 500, and
        // the brands page showed an empty list. Eager-load only the columns
        // needed and count distinct non-null categories in PHP instead.
        $brands = Brand::query()
            ->withCount('products')
            ->with('products:id,brand_id,category_id')
            ->orderBy('name')
            ->get()
            ->map(static function (Brand $brand) use ($store): array {
                $categoriesCount = $brand->products
                    ->pluck('category_id')
                    ->filter(static fn ($categoryId): bool => $categoryId !== null && $categoryId !== '')
                    ->unique()
                    ->count();

                return [
                    'id' => $brand->id,
                    'name' => $brand->name,
                    'status' => $brand->status,
                    'store_id' => $brand->store_id,
                    'store_name' => $store->name,
                    'products_count' => (int) $brand->products_count,
                    'total_products' => (int) $brand->products_count,
                    'total_quantity' => 0,
                    'categories_count' => $categoriesCount,
                    'category_count' => $categoriesCount,
                ];
            })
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

        // Owner: any of their stores. Manager: their own store only.
        $store = $this->resolveOwnedStore($request);

        /** @var Owner|Manager $actor */
        $actor = $request->user();

        TenantContext::set($store);
        $this->assertNameIsUniqueInStore($validated['name']);
        $brand = $this->brands->create($actor, $store, $validated['name']);

        return response()->json(['data' => [
            'id' => $brand->id,
            'name' => $brand->name,
            'status' => $brand->status,
            'store_id' => $brand->store_id,
            'store_name' => $store->name,
        ]], 201);
    }

    public function update(Request $request, string $brand): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        // Owner: any of their stores. Manager: their own store only.
        // Manual load by string id (no route-model binding) so the tenant
        // scope is set before the brand is fetched, like destroy().
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $record = Brand::query()->findOrFail($brand);
        $this->authorize('update', $record);

        /** @var Owner|Manager $actor */
        $actor = $request->user();

        $this->assertNameIsUniqueInStore($validated['name'], $record->id);
        $updated = $this->brands->update($actor, $record, $validated['name']);

        return response()->json(['data' => [
            'id' => $updated->id,
            'name' => $updated->name,
            'status' => $updated->status,
            'store_id' => $updated->store_id,
            'store_name' => $store->name,
        ]]);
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
                'message' => 'Brand cannot be removed while products reference it.',
            ], 409);
        }

        return response()->json(['status' => 'archived']);
    }

    /**
     * Brand names must be unique within a store (case-insensitive).
     * The tenant scope already limits the query to the current store,
     * and soft-deleted (removed) brands do not block re-adding a name.
     */
    private function assertNameIsUniqueInStore(string $name, ?string $exceptBrandId = null): void
    {
        $exists = Brand::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptBrandId !== null, fn ($query) => $query->whereKeyNot($exceptBrandId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'A brand with this name already exists in this store.',
            ]);
        }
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
