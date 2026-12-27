<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Expense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\StockBalance;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OwnerDashboardController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        // Daily = today. Monthly = the whole calendar month
        // (e.g. December: 1 Dec to 31 Dec), not the last 30 days.
        $period = $request->query('period') === 'monthly' ? 'monthly' : 'daily';
        $start = $period === 'monthly' ? now()->startOfMonth() : now()->startOfDay();
        $end = $period === 'monthly' ? now()->endOfMonth() : now()->endOfDay();

        $stores = Store::query()
            ->where('owner_id', $owner->id)
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'status', 'retail_address', 'email', 'phone']);

        $managersByStore = Manager::query()
            ->where(function ($query) use ($owner, $stores) {
                $query->where('owner_id', $owner->id)
                    ->orWhereIn('store_id', $stores->pluck('id'));
            })
            ->orderBy('name')
            ->get(['id', 'store_id', 'name', 'username', 'email'])
            ->groupBy('store_id');

        $storeList = $stores->map(static function (Store $store) use ($managersByStore): array {
            $managers = $managersByStore->get($store->id, collect());

            return [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
                'status' => $store->status,
                'retail_address' => $store->retail_address, 'email' => $store->email, 'phone' => $store->phone, 'manager_count' => $managers->count(),
                'managers' => $managers->map(static fn (Manager $manager): array => [
                    'id' => $manager->id,
                    'name' => $manager->name,
                    'username' => $manager->username,
                    'email' => $manager->email,
                ])->values(),
            ];
        })->values();

        $stockItems = (float) StockBalance::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->sum('quantity_on_hand');

        $brands = Brand::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->count();

        $sales = (float) SaleInvoice::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->whereIn('status', ['completed', 'partially_paid', 'due'])
            ->whereBetween('created_at', [$start, $end])
            ->sum('total_amount');

        $expenses = (float) Expense::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->where('status', 'approved')
            ->whereBetween('created_at', [$start, $end])
            ->sum('amount');

        $deletedProducts = Product::onlyTrashed()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->whereBetween('deleted_at', [$start, $end])
            ->count();

        return response()->json([
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'stores' => $stores->count(),
            'stock_items' => $stockItems == (int) $stockItems ? (int) $stockItems : $stockItems,
            'brands' => $brands,
            'sales' => number_format($sales, 4, '.', ''),
            'expenses' => number_format($expenses, 4, '.', ''),
            'deleted_products' => $deletedProducts,
            // Legacy field names kept for existing consumers.
            'today_sales' => number_format($sales, 4, '.', ''),
            'today_expenses' => number_format($expenses, 4, '.', ''),
            'today_deleted_products' => $deletedProducts,
            'store_limit' => $owner->store_limit,
            'store_count' => $owner->store_count,
            'store_list' => $storeList,
        ]);
    }
}
