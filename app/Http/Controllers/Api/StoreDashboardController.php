<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StoreDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $isOwner = $request->user() instanceof Owner;
        $today = now()->startOfDay();
        $monthStart = now()->startOfMonth();
        $yearStart = now()->startOfYear();

        // Today's sales
        $salesToday = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $today)
            ->sum('total_amount');

        $ordersToday = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $today)
            ->count();

        // This month/year
        $salesMonth = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $monthStart)
            ->sum('total_amount');

        $salesYear = SaleInvoice::query()
            ->where('store_id', $store->id)
            ->where('created_at', '>=', $yearStart)
            ->sum('total_amount');

        // Low stock (quantity_on_hand <= low_stock_threshold)
        $lowStock = Product::query()
            ->where('products.store_id', $store->id)
            ->whereHas('stockBalance', function ($q) {
                $q->whereRaw('CAST(stock_balances.quantity_on_hand AS DECIMAL(10,4)) <= products.low_stock_threshold');
            })
            ->with('stockBalance')
            ->join('stock_balances', 'products.id', '=', 'stock_balances.product_id')
            ->orderByRaw('CAST(stock_balances.quantity_on_hand AS DECIMAL(10,4)) ASC')
            ->limit(10)
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'quantity_on_hand' => $product->stockBalance?->quantity_on_hand ?? '0.0000',
                    'low_stock_threshold' => $product->low_stock_threshold,
                ];
            });

        // Pending approvals
        $pendingApprovals = [
            'stock_adjustments' => StockAdjustment::query()
                ->where('store_id', $store->id)
                ->where('status', 'pending')
                ->count(),
        ];

        // Charts data
        $charts = [
            'daily_sales_last_30_days' => $this->dailySalesChart($store),
            'monthly_sales_last_12_months' => $this->monthlySalesChart($store),
            'payment_methods' => $this->paymentMethodsChart($store),
            'top_categories' => $this->topCategoriesChart($store),
        ];

        $data = [
            'sales_today' => (string) $salesToday,
            'orders_today' => (int) $ordersToday,
            'sales_this_month' => (string) $salesMonth,
            'sales_this_year' => (string) $salesYear,
            'low_stock' => $lowStock,
            'pending_approvals' => $pendingApprovals,
            'charts' => $charts,
        ];

        if ($isOwner) {
            $data['net_profit'] = (string) $this->calculateNetProfit($store);
            $data['cost_of_goods_sold'] = (string) $this->calculateCOGS($store);
            $data['gross_margin'] = $this->calculateGrossMargin($store);
        }

        return response()->json(['data' => $data]);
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

    private function dailySalesChart(Store $store): array
    {
        $days = 30;
        $data = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->startOfDay();
            $nextDate = $date->copy()->addDay();
            $total = SaleInvoice::query()
                ->where('store_id', $store->id)
                ->where('created_at', '>=', $date)
                ->where('created_at', '<', $nextDate)
                ->sum('total_amount');
            $data[] = ['date' => $date->format('Y-m-d'), 'total' => (string) $total];
        }
        return $data;
    }

    private function monthlySalesChart(Store $store): array
    {
        $months = 12;
        $data = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $date = now()->subMonths($i)->startOfMonth();
            $nextDate = $date->copy()->addMonth();
            $total = SaleInvoice::query()
                ->where('store_id', $store->id)
                ->where('created_at', '>=', $date)
                ->where('created_at', '<', $nextDate)
                ->sum('total_amount');
            $data[] = ['month' => $date->format('Y-m'), 'total' => (string) $total];
        }
        return $data;
    }

    private function paymentMethodsChart(Store $store): array
    {
        return DB::table('sales_payments')
            ->where('store_id', $store->id)
            ->select('method', DB::raw('SUM(amount) as total'))
            ->groupBy('method')
            ->orderByDesc('total')
            ->get()
            ->map(function ($row) {
                return ['method' => $row->method, 'total' => (string) $row->total];
            })
            ->toArray();
    }

    private function topCategoriesChart(Store $store): array
    {
        return DB::table('sale_items')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->where('sale_items.store_id', $store->id)
            ->select('categories.name', DB::raw('SUM(sale_items.net_amount) as total'))
            ->groupBy('categories.name')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(function ($row) {
                return ['category' => $row->name, 'total' => (string) $row->total];
            })
            ->toArray();
    }

    private function calculateNetProfit(Store $store): string
    {
        // Simplified: revenue - cogs - expenses
        $revenue = SaleInvoice::query()->where('store_id', $store->id)->sum('total_amount');
        $cogs = $this->calculateCOGS($store);
        $expenses = \App\Models\Expense::query()
            ->where('store_id', $store->id)
            ->where('status', 'approved')
            ->sum('amount');
        
        return (string) max(0, $revenue - $cogs - $expenses);
    }

    private function calculateCOGS(Store $store): string
    {
        $sum = DB::table('stock_ledgers')
            ->where('store_id', $store->id)
            ->whereIn('type', ['sale', 'return_out', 'adjustment_out', 'damage', 'lost'])
            ->sum(DB::raw('CAST(quantity_delta AS DECIMAL(10,4)) * unit_cost'));

        return (string) $sum;
    }

    private function calculateGrossMargin(Store $store): string
    {
        $revenue = SaleInvoice::query()->where('store_id', $store->id)->sum('total_amount');
        if ($revenue == 0) {
            return '0.00';
        }
        $cogs = $this->calculateCOGS($store);
        $margin = (($revenue - $cogs) / $revenue) * 100;
        return number_format($margin, 2, '.', '');
    }
}
