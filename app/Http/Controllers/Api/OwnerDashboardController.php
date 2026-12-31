<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Expense;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\OwnerPurchase;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\StockBalance;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OwnerDashboardController extends Controller
{
    /** Invoice statuses counted as sales; returned/void/cancelled are excluded. */
    private const SALES_STATUSES = ['completed', 'partially_paid', 'due'];

    public function summary(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        // Daily = today. Monthly = the whole calendar month
        // (e.g. December: 1 Dec to 31 Dec), not the last 30 days.
        // Yearly = the whole calendar year (1 Jan to 31 Dec).
        $period = $request->query('period');
        $period = in_array($period, ['daily', 'monthly', 'yearly'], true) ? $period : 'daily';
        [$start, $end] = match ($period) {
            'monthly' => [now()->startOfMonth(), now()->endOfMonth()],
            'yearly' => [now()->startOfYear(), now()->endOfYear()],
            default => [now()->startOfDay(), now()->endOfDay()],
        };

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

        // Brands are owner-wide: one shared count for the owner
        // (removed brands excluded by the soft-delete scope).
        $brands = Brand::query()
            ->forOwner((string) $owner->id)
            ->count();

        $sales = (float) SaleInvoice::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->whereIn('status', self::SALES_STATUSES)
            ->whereBetween('created_at', [$start, $end])
            ->sum('total_amount');

        // Approved expenses only, by expense_date (legacy rows fall back
        // to their created_at date until the backfill migration runs).
        $expensesQuery = Expense::query()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->where('status', 'approved');
        if (Schema::hasColumn('expenses', 'expense_date')) {
            $expensesQuery->whereRaw(
                'COALESCE(expense_date, DATE(created_at)) BETWEEN ? AND ?',
                [$start->toDateString(), $end->toDateString()],
            );
        } else {
            $expensesQuery->whereBetween('created_at', [$start, $end]);
        }
        $expenses = (float) $expensesQuery->sum('amount');

        $deletedProducts = Product::onlyTrashed()
            ->withoutGlobalScopes()
            ->where('owner_id', $owner->id)
            ->whereBetween('deleted_at', [$start, $end])
            ->count();

        // Business Report: stock bought by the owner (Stock Purchase)
        // in the period, by invoice_date (created_at when no date set).
        // Store-level purchases are NOT added here, to avoid double
        // counting stock the owner already bought and distributed.
        $stockPurchased = 0.0;
        $stockPurchaseCount = 0;
        if (Schema::hasTable('owner_purchases') && Schema::hasColumn('owner_purchases', 'invoice_amount')) {
            $purchasesQuery = OwnerPurchase::query()
                ->where('owner_id', $owner->id)
                ->whereRaw(
                    'COALESCE(invoice_date, DATE(created_at)) BETWEEN ? AND ?',
                    [$start->toDateString(), $end->toDateString()],
                );
            $stockPurchased = (float) (clone $purchasesQuery)->sum('invoice_amount');
            $stockPurchaseCount = (clone $purchasesQuery)->count();
        }

        // Total Profit, true method first: Sales - COGS - Expenses.
        // COGS = sold quantity x purchase price (variant price when set,
        // otherwise product price) for the same invoices counted as
        // sales. Sale items store no historical cost, so this uses the
        // current purchase price. When no sold item has a purchase
        // price, fall back to Sales - Stock Purchased - Expenses and
        // say so in profit_method / profit_note.
        $cogsRow = DB::table('sale_items')
            ->join('sale_invoices', 'sale_invoices.id', '=', 'sale_items.sale_invoice_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'sale_items.product_variant_id')
            ->where('sale_invoices.owner_id', $owner->id)
            ->whereIn('sale_invoices.status', self::SALES_STATUSES)
            ->whereBetween('sale_invoices.created_at', [$start, $end])
            ->selectRaw(
                'COALESCE(SUM(sale_items.quantity * COALESCE(NULLIF(product_variants.purchase_price, 0), products.purchase_price, 0)), 0) AS cogs,'
                .' COALESCE(SUM(sale_items.quantity), 0) AS sold_qty,'
                .' COALESCE(SUM(CASE WHEN COALESCE(NULLIF(product_variants.purchase_price, 0), products.purchase_price, 0) > 0 THEN sale_items.quantity ELSE 0 END), 0) AS costed_qty'
            )
            ->first();
        $cogs = (float) ($cogsRow->cogs ?? 0);
        $soldQty = (float) ($cogsRow->sold_qty ?? 0);
        $costedQty = (float) ($cogsRow->costed_qty ?? 0);

        if ($costedQty > 0) {
            $totalProfit = $sales - $cogs - $expenses;
            $profitMethod = 'sales_minus_cogs_minus_expenses';
            $profitNote = 'Total Profit = Sales - COGS - Expenses. COGS is sold quantity x purchase price.'
                .($costedQty < $soldQty ? ' Some sold items have no purchase price, so COGS may be understated.' : '');
        } else {
            $totalProfit = $sales - $stockPurchased - $expenses;
            $profitMethod = 'sales_minus_stock_purchased_minus_expenses';
            $profitNote = 'Total Profit = Sales - Stock Purchased - Expenses (no purchase-price cost data for sold items in this period).';
        }

        $report = [
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'stock_purchased_amount' => number_format($stockPurchased, 4, '.', ''),
            'stock_purchase_count' => $stockPurchaseCount,
            'stock_purchased_source' => 'owner_purchases.invoice_amount by invoice_date (created_at when invoice_date is empty); store purchases are not added',
            'sales_amount' => number_format($sales, 4, '.', ''),
            'expenses_amount' => number_format($expenses, 4, '.', ''),
            'cogs_amount' => number_format($cogs, 4, '.', ''),
            'total_profit' => number_format($totalProfit, 4, '.', ''),
            'profit_method' => $profitMethod,
            'profit_note' => $profitNote,
        ];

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
            // Business Report (same period as the cards above).
            'report' => $report,
            'stock_purchased_amount' => $report['stock_purchased_amount'],
            'sales_amount' => $report['sales_amount'],
            'expenses_amount' => $report['expenses_amount'],
            'cogs_amount' => $report['cogs_amount'],
            'total_profit' => $report['total_profit'],
            'profit_method' => $profitMethod,
            'profit_note' => $profitNote,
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
