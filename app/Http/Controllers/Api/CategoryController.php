<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\ManageCategory;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class CategoryController extends Controller
{
    public function __construct(private readonly ManageCategory $categories)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Category::class);
        $store = $this->resolveOwnedStore($request);

        TenantContext::set($store);

        $categories = Category::query()
            ->withCount('products')
            ->with('products.stockBalance')
            ->orderBy('name')
            ->get()
            ->map(static function (Category $category): array {
                $quantity = $category->products->sum(
                    static fn ($product): float => (float) ($product->stockBalance?->quantity_on_hand ?? 0)
                );

                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'status' => $category->status,
                    'products_count' => (int) $category->products_count,
                    'total_quantity' => $quantity == (int) $quantity ? (int) $quantity : $quantity,
                ];
            })
            ->values(); 

        return response()->json(['data' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Category::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        /** @var Owner $owner */
        $owner = $request->user();
        $store = Store::query()->where('owner_id', $owner->id)->findOrFail($validated['store_id']);

        TenantContext::set($store);
        $category = $this->categories->create($owner, $store, $validated['name']);

        return response()->json(['data' => [
            'id' => $category->id,
            'name' => $category->name,
            'status' => $category->status,
        ]], 201);
    }

    public function destroy(Request $request, string $category): JsonResponse
    {
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $record = Category::query()->findOrFail($category);
        $this->authorize('delete', $record);

        /** @var Owner $owner */
        $owner = $request->user();

        try {
            $this->categories->archive($owner, $record);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'code' => $exception->getMessage(),
                'message' => 'Category cannot be archived while products reference it.',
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
