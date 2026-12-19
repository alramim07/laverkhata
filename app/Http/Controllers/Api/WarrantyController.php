<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\SerializedUnit;
use App\Models\Store;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class WarrantyController extends Controller
{
    public function storeClaim(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'serialized_unit_id' => ['required', 'string'],
            'issue' => ['required', 'string', 'max:1000'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $unit = SerializedUnit::query()->whereKey($validated['serialized_unit_id'])->first();
        if ($unit === null || (string) $unit->store_id !== (string) $store->id) {
            abort(404);
        }
        if ($unit->status !== 'sold') {
            abort(422, 'Unit must be sold to claim warranty.');
        }

        $warranty = Warranty::query()->where('serialized_unit_id', $unit->id)->first();
        if ($warranty === null) {
            abort(404, 'No warranty found for this unit.');
        }
        if ($warranty->status !== 'available') {
            abort(409, 'Warranty is not available for claim.');
        }
        if (now()->toDateString() > $warranty->end_date) {
            abort(409, 'Warranty has expired.');
        }

        $claim = WarrantyClaim::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'warranty_id' => $warranty->id,
            'serialized_unit_id' => $unit->id,
            'issue' => $validated['issue'],
            'status' => 'open',
            'recorded_by' => (string) $request->user()->getAuthIdentifier(),
        ]);

        $warranty->status = 'claimed';
        $warranty->save();

        return response()->json(['data' => $this->payload($claim)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $claims = WarrantyClaim::query()
            ->where('store_id', $store->id)
            ->with('warranty')
            ->latest()
            ->paginate(50);

        return response()->json(['data' => $claims->items()]);
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if ($storeId === '') {
            abort(422, 'store_id is required.');
        }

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

    /**
     * @return array<string,mixed>
     */
    private function payload(WarrantyClaim $claim): array
    {
        return [
            'id' => $claim->id,
            'warranty_id' => $claim->warranty_id,
            'serialized_unit_id' => $claim->serialized_unit_id,
            'issue' => $claim->issue,
            'status' => $claim->status,
        ];
    }
}
