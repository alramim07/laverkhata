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
    /** Invoice statuses excluded from every sales aggregate (same as Sell Report). */
    private const EXCLUDED_INVOICE_STATUSES = ['returned', 'void', 'voided', 'cancelled'];

    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $isOwner = $request->user() instanceof Owner;
        $today = now()->startOfDay();
        $monthStart = now()->startOfMonth();
        $yearStart = now()->startOfYear();

        // Today's sales (returned/void/cancelled invoices excluded)
        $salesToday = $this->saleInvoices($store)
            ->where('created_at', '>=', $today)
            ->sum('total_amount');

        $ordersToday = $this->saleInvoices($store)
            ->where('created_at', '>=', $today)
            ->count();

        // This month/year
        $salesMonth = $this->saleInvoices($store)
            ->where('created_at', '>=', $monthStart)
            ->sum('total_amount');

        $salesYear = $this->saleInvoices($store)
            ->where('created_at', '>=', $yearStart)
            ->sum('total_amount');

        // Low stock (quantity_on_hand <= low_stock_threshold)
        $lowStock = Product::query()
            ->where('products.store_id', $store->id)
            ->whereHas('stockBalance', function ($q) {
                // Threshold 0 means unset: alert at 5 or below.
                $q->whereRaw('CAST(stock_balances.quantity_on_hand AS DECIMAL(10,4)) <= CASE WHEN products.low_stock_threshold > 0 THEN products.low_stock_threshold ELSE 5 END');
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

        // Shape the dashboard pages (store + owner report section) consume.
        $report = [
            'store' => ['id' => $store->id, 'name' => $store->name, 'slug' => $store->slug],
            'this_month' => [
                'total_sales' => number_format((float) $salesMonth, 2, '.', ''),
                // Net Profit is shown to owner and manager alike; a manager
                // only ever reaches their own store (resolveStore), so this
                // is always their own store's monthly profit.
                'net_profit' => number_format((float) $this->calculateNetProfit($store, $monthStart), 2, '.', ''),
                'invoice_due' => number_format($this->invoiceDue($store, $monthStart), 2, '.', ''),
                'total_sell_return' => number_format((float) \App\Models\SaleReturn::query()
                    ->where('store_id', $store->id)
                    ->where('created_at', '>=', $monthStart)
                    ->sum('refund_amount'), 2, '.', ''),
            ],
            'this_year' => [
                'invoice_due' => number_format($this->invoiceDue($store, $yearStart), 2, '.', ''),
                'total_purchase' => number_format($this->purchaseTotal($store, $yearStart), 2, '.', ''),
                'purchase_due' => '0.00',
                'total_purchase_return' => '0.00',
                'expense' => number_format((float) \App\Models\Expense::query()
                    ->where('store_id', $store->id)
                    ->where('status', 'approved')
                    // Expense period is expense_date, not the day the row
                    // was entered (same rule as Owner Business Report).
                    ->whereRaw('COALESCE(expense_date, DATE(created_at)) >= ?', [$yearStart->toDateString()])
                    ->sum('amount'), 2, '.', ''),
            ],
            'sales_last_30_days' => collect($charts['daily_sales_last_30_days'])
                ->map(static fn (array $row): array => [
                    'label' => \Illuminate\Support\Carbon::parse($row['date'])->format('d M'),
                    'total' => (float) $row['total'],
                ])->values()->all(),
            'sales_current_year' => $this->currentYearSalesChart($store),
            'brand_sales_30_days' => $this->brandSalesChart($store, now()->subDays(29)->startOfDay()),
            'brand_sales_year' => $this->brandSalesChart($store, $yearStart),
            'low_stock_alerts' => $lowStock->map(static fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'sku' => null,
                'stock' => (int) (float) $row['quantity_on_hand'],
            ])->values()->all(),
        ];

        return response()->json(array_merge($report, ['data' => $data]));
    }

    /** Sales invoices for aggregates: returned/void/cancelled never count. */
    private function saleInvoices(Store $store): \Illuminate\Database\Eloquent\Builder
    {
        return SaleInvoice::query()
            ->where('store_id', $store->id)
            ->whereNotIn('status', self::EXCLUDED_INVOICE_STATUSES);
    }

    private function currentYearSalesChart(Store $store): array
    {
        $data = [];
        for ($month = 1; $month <= 12; $month++) {
            $date = now()->startOfYear()->addMonths($month - 1);
            $total = $this->saleInvoices($store)
                ->where('created_at', '>=', $date)
                ->where('created_at', '<', $date->copy()->addMonth())
                ->sum('total_amount');
            $data[] = ['label' => $date->format('M'), 'total' => (float) $total];
        }

        return $data;
    }

    private function brandSalesChart(Store $store, \Illuminate\Support\Carbon $from): array
    {
        return DB::table('sale_items')
            ->join('sale_invoices', 'sale_items.sale_invoice_id', '=', 'sale_invoices.id')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            // Brands are owner-wide; the owner condition keeps another
            // owner's brand name out of this store's chart.
            ->leftJoin('brands', function ($join) use ($store): void {
                $join->on('products.brand_id', '=', 'brands.id')
                    ->where('brands.owner_id', '=', $store->owner_id);
            })
            ->whereNotIn('sale_invoices.status', self::EXCLUDED_INVOICE_STATUSES)
            ->where('sale_items.store_id', $store->id)
            ->where('sale_items.created_at', '>=', $from)
            ->select(DB::raw("COALESCE(brands.name, 'No Brand') as brand"), DB::raw('SUM(sale_items.net_amount) as total'))
            ->groupBy('brand')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(static fn ($row): array => ['brand' => $row->brand, 'total' => (float) $row->total])
            ->toArray();
    }

    private function invoiceDue(Store $store, \Illuminate\Support\Carbon $from): float
    {
        $invoiced = (float) $this->saleInvoices($store)
            ->where('created_at', '>=', $from)
            ->sum('total_amount');
        $paid = (float) DB::table('sales_payments')
            ->join('sale_invoices', 'sales_payments.sale_invoice_id', '=', 'sale_invoices.id')
            ->whereNotIn('sale_invoices.status', self::EXCLUDED_INVOICE_STATUSES)
            ->where('sales_payments.store_id', $store->id)
            ->where('sales_payments.created_at', '>=', $from)
            ->sum('sales_payments.amount');

        return max(0, $invoiced - $paid);
    }

    private function purchaseTotal(Store $store, \Illuminate\Support\Carbon $from): float
    {
        $total = 0.0;
        $purchases = \App\Models\Purchase::query()
            ->where('store_id', $store->id)
            ->whereIn('status', ['approved_awaiting_receipt', 'partially_received', 'received_awaiting_final_confirmation', 'finalized'])
            ->where('created_at', '>=', $from)
            ->get(['items_json']);
        foreach ($purchases as $purchase) {
            foreach (is_array($purchase->items_json) ? $purchase->items_json : [] as $item) {
                if (is_array($item) && is_numeric($item['cost'] ?? null)) {
                    $total += (float) $item['cost'] * max(1, (int) ($item['qty'] ?? 1));
                }
            }
        }

        return $total;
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
            $total = $this->saleInvoices($store)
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
            $total = $this->saleInvoices($store)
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
            ->join('sale_invoices', 'sales_payments.sale_invoice_id', '=', 'sale_invoices.id')
            ->whereNotIn('sale_invoices.status', self::EXCLUDED_INVOICE_STATUSES)
            ->where('sales_payments.store_id', $store->id)
            ->select('sales_payments.method', DB::raw('SUM(sales_payments.amount) as total'))
            ->groupBy('sales_payments.method')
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
            ->join('sale_invoices', 'sale_items.sale_invoice_id', '=', 'sale_invoices.id')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->whereNotIn('sale_invoices.status', self::EXCLUDED_INVOICE_STATUSES)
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

    private function calculateNetProfit(Store $store, ?\Illuminate\Support\Carbon $from = null): string
    {
        // Revenue - COGS - expenses for the period (all-time when $from is
        // null). Returned/void/cancelled invoices excluded throughout.
        // A loss stays negative instead of being clamped to zero.
        $revenueQuery = $this->saleInvoices($store);
        $expenseQuery = \App\Models\Expense::query()
            ->where('store_id', $store->id)
            ->where('status', 'approved');
        if ($from !== null) {
            $revenueQuery->where('created_at', '>=', $from);
            // expense_date decides the period; created_at is only the
            // entry day (demo/backdated expenses must not land in the
            // month they were typed in).
            $expenseQuery->whereRaw('COALESCE(expense_date, DATE(created_at)) >= ?', [$from->toDateString()]);
        }

        return (string) ((float) $revenueQuery->sum('total_amount')
            - (float) $this->calculateCOGS($store, $from)
            - (float) $expenseQuery->sum('amount'));
    }

    private function calculateCOGS(Store $store, ?\Illuminate\Support\Carbon $from = null): string
    {
        // Sale movements carry a negative quantity_delta, so ABS() is
        // required; without it COGS was negative and inflated profit.
        $query = DB::table('stock_ledgers')
            ->join('sale_invoices', 'stock_ledgers.source_id', '=', 'sale_invoices.id')
            ->where('stock_ledgers.store_id', $store->id)
            ->where('stock_ledgers.type', 'sale')
            ->where('stock_ledgers.source_type', 'sale_invoice')
            ->whereNotIn('sale_invoices.status', self::EXCLUDED_INVOICE_STATUSES);
        if ($from !== null) {
            // COGS belongs to the invoice's period, same as revenue.
            // Filtering by the ledger row's created_at pulled COGS of
            // older (backdated/demo) invoices into the current month
            // while their revenue stayed in the old month, producing a
            // huge fake loss.
            $query->where('sale_invoices.created_at', '>=', $from);
        }

        $sum = $query->sum(DB::raw('ABS(CAST(stock_ledgers.quantity_delta AS DECIMAL(10,4))) * COALESCE(stock_ledgers.unit_cost, 0)'));

        return (string) $sum;
    }

    private function calculateGrossMargin(Store $store): string
    {
        $revenue = $this->saleInvoices($store)->sum('total_amount');
        if ($revenue == 0) {
            return '0.00';
        }
        $cogs = $this->calculateCOGS($store);
        $margin = (($revenue - $cogs) / $revenue) * 100;
        return number_format($margin, 2, '.', '');
    }
}
