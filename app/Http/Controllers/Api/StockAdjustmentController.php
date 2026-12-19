<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Stock\ApproveAdjustment;
use App\Actions\Stock\RequestAdjustment;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class StockAdjustmentController extends Controller
{
    public function __construct(
        private readonly RequestAdjustment $requestAdjustment,
        private readonly ApproveAdjustment $approveAdjustment,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'product_id' => ['required', 'string'],
            'product_variant_id' => ['nullable', 'string'],
            'quantity_delta' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        try {
            $adjustment = $this->requestAdjustment->handle($request->user(), $store, $validated);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->payload($adjustment)], 201);
    }

    public function approve(Request $request, StockAdjustment $stockAdjustment): JsonResponse
    {
        $store = $this->resolveOwnedStore($request, (string) $request->query('store_id', $request->input('store_id', $stockAdjustment->store_id)));
        TenantContext::set($store);
        if ((string) $stockAdjustment->store_id !== (string) $store->id) {
            abort(404);
        }

        /** @var Owner $owner */
        $owner = $request->user();

        try {
            $adjustment = $this->approveAdjustment->handle($owner, $stockAdjustment);
        } catch (DomainException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->payload($adjustment)]);
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        $store = Store::query()->find($storeId);
        if ($store === null) {
            abort(404);
        }
        if ($user instanceof Owner) {
            if ($store->owner_id !== $user->id) {
                abort(403);
            }
            return $store;
        }
        if ((string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(StockAdjustment $adjustment): array
    {
        return [
            'id' => $adjustment->id,
            'store_id' => $adjustment->store_id,
            'product_id' => $adjustment->product_id,
            'quantity_delta' => $adjustment->quantity_delta,
            'reason' => $adjustment->reason,
            'status' => $adjustment->status,
        ];
    }
}
