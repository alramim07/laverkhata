<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\StockLedger;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StockHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'product_id' => ['nullable', 'string'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $query = StockLedger::query()->where('store_id', $store->id)->orderByDesc('created_at');
        if (! empty($validated['product_id'])) {
            $query->where('product_id', $validated['product_id']);
        }

        $data = $query->limit(200)->get()->map(static fn (StockLedger $row): array => [
            'id' => $row->id,
            'product_id' => $row->product_id,
            'type' => $row->type,
            'direction' => (float) $row->quantity_delta >= 0 ? 'in' : 'out',
            'quantity_delta' => $row->quantity_delta,
            'source_type' => $row->source_type,
            'source_id' => $row->source_id,
            'created_at' => optional($row->created_at)->toISOString(),
        ])->values();

        return response()->json(['data' => $data]);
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
}
