<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\ManageBrand;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Manager;
use App\Models\Owner;
use App\Tenancy\TenantScope;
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
        $ownerId = $this->resolveOwnerId($request);

        // Brands are shared owner-wide across all stores: any legacy
        // store_id query param is accepted and ignored.
        // Do not use withCount() with distinct()->select('category_id') here:
        // Laravel turns withCount into a count(*) aggregate subquery, so that
        // combination produces invalid SQL. Eager-load only the columns
        // needed and count distinct non-null categories in PHP instead.
        // Product counts span every store of the owner, so the per-store
        // tenant scope is removed from the product relation queries.
        $brands = Brand::query()
            ->forOwner($ownerId)
            ->withCount(['products' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)])
            ->with(['products' => fn ($query) => $query
                ->withoutGlobalScope(TenantScope::class)
                ->select(['id', 'brand_id', 'category_id'])])
            ->orderBy('name')
            ->get()
            ->map(static function (Brand $brand): array {
                $categoriesCount = $brand->products
                    ->pluck('category_id')
                    ->filter(static fn ($categoryId): bool => $categoryId !== null && $categoryId !== '')
                    ->unique()
                    ->count();

                return [
                    'id' => $brand->id,
                    'owner_id' => $brand->owner_id,
                    'name' => $brand->name,
                    'status' => $brand->status,
                    // Legacy shape for older clients: brands have no store.
                    'store_id' => null,
                    'store_name' => null,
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
            // Legacy param: accepted and ignored. The owner creates a
            // brand once with no store; a manager's brand belongs to
            // their store's owner and is shared owner-wide.
            'store_id' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $ownerId = $this->resolveOwnerId($request);

        /** @var Owner|Manager $actor */
        $actor = $request->user();

        $this->assertNameIsUniqueForOwner($ownerId, $validated['name']);
        $brand = $this->brands->create($actor, $validated['name']);

        return response()->json(['data' => $this->payload($brand)], 201);
    }

    public function update(Request $request, string $brand): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $ownerId = $this->resolveOwnerId($request);

        // Owner-scoped load: another owner's brand is a 404, never a leak.
        $record = Brand::query()->forOwner($ownerId)->findOrFail($brand);
        $this->authorize('update', $record);

        /** @var Owner|Manager $actor */
        $actor = $request->user();

        // Renaming onto a removed brand's name would collide with the
        // one-row-per-owner-and-name database rule, so removed rows
        // also block a rename (re-adding the name restores it instead).
        $this->assertNameIsUniqueForOwner($ownerId, $validated['name'], $record->id, includeRemoved: true);
        $updated = $this->brands->update($actor, $record, $validated['name']);

        return response()->json(['data' => $this->payload($updated)]);
    }

    public function destroy(Request $request, string $brand): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        $record = Brand::query()->forOwner((string) $user->id)->findOrFail($brand);
        $this->authorize('delete', $record);

        try {
            $this->brands->archive($user, $record);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'code' => $exception->getMessage(),
                'message' => 'Brand cannot be removed while products reference it.',
            ], 409);
        }

        return response()->json(['status' => 'archived']);
    }

    /**
     * Brand names must be unique per owner (case-insensitive).
     * Removed (soft-deleted) brands do not block re-adding a name;
     * the action restores that row instead of inserting a duplicate.
     */
    private function assertNameIsUniqueForOwner(
        string $ownerId,
        string $name,
        ?string $exceptBrandId = null,
        bool $includeRemoved = false,
    ): void {
        $exists = Brand::query()
            ->when($includeRemoved, fn ($query) => $query->withTrashed())
            ->forOwner($ownerId)
            ->whereRaw('LOWER(name) = ?', [Brand::normalizeName($name)])
            ->when($exceptBrandId !== null, fn ($query) => $query->whereKeyNot($exceptBrandId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'A brand with this name already exists.',
            ]);
        }
    }

    private function resolveOwnerId(Request $request): string
    {
        $user = $request->user();
        if ($user instanceof Owner) {
            return (string) $user->id;
        }

        if ($user instanceof Manager) {
            // Manager rows may have a null owner_id (older records): fall
            // back to the owner of the manager's store, like suppliers.
            $ownerId = $user->owner_id ?? $user->store?->owner_id;
            if ($ownerId !== null) {
                return (string) $ownerId;
            }
        }

        abort(403);
    }

    /** @return array<string, mixed> */
    private function payload(Brand $brand): array
    {
        return [
            'id' => $brand->id,
            'owner_id' => $brand->owner_id,
            'name' => $brand->name,
            'status' => $brand->status,
            // Legacy shape for older clients: brands have no store.
            'store_id' => null,
            'store_name' => null,
        ];
    }
}
