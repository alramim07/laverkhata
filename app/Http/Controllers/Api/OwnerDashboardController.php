<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OwnerDashboardController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $stores = Store::query()
            ->where('owner_id', $owner->id)
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'status']);

        $managerCounts = Manager::query()
            ->where('owner_id', $owner->id)
            ->selectRaw('store_id, count(*) as aggregate')
            ->groupBy('store_id')
            ->pluck('aggregate', 'store_id');

        $storeList = $stores->map(static fn (Store $store): array => [
            'id' => $store->id,
            'name' => $store->name,
            'slug' => $store->slug,
            'status' => $store->status,
            'manager_count' => (int) ($managerCounts[$store->id] ?? 0),
        ])->values();

        // Catalog/sales/expense tables land in later tasks; return stable zeros
        // from aggregate rows only so the landing page never scans transactions.
        return response()->json([
            'stores' => $stores->count(),
            'stock_items' => 0,
            'brands' => 0,
            'today_sales' => '0.0000',
            'today_expenses' => '0.0000',
            'store_limit' => $owner->store_limit,
            'store_count' => $owner->store_count,
            'store_list' => $storeList,
        ]);
    }
}
