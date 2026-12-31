<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\OwnerDistribution;
use App\Models\OwnerPurchase;
use App\Models\Store;
use App\Services\JournalService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class OwnerPurchaseController extends Controller
{
    public function __construct(private readonly JournalService $journal)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);

        $purchases = OwnerPurchase::query()
            ->where('owner_id', $owner->id)
            ->with('distributions')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (OwnerPurchase $p) => $this->purchasePayload($p));

        return response()->json(['data' => $purchases]);
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate($this->itemRules() + [
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'supplier_id' => ['nullable', 'string'],
            // Paid From: null/absent = company Cash in Hand.
            'payment_account_id' => ['nullable', 'string'],
            'invoice_no' => ['required', 'string', 'max:255'],
            'invoice_date' => ['nullable', 'date'],
            'invoice_amount' => ['required', 'numeric', 'min:0'],
            'paid_amount' => ['required', 'numeric', 'min:0', 'lte:invoice_amount'],
        ], [], [
            'items.*.sale' => 'MRP',
        ]);

        $invoiceAmount = round((float) $validated['invoice_amount'], 2);
        $paidAmount = round((float) $validated['paid_amount'], 2);

        // Resolve the supplier link: explicit id (must be the owner's)
        // or an exact name match against the owner's suppliers, so the
        // AP subledger and supplier payments can find this purchase.
        $supplierId = $validated['supplier_id'] ?? null;
        $supplierName = $validated['supplier_name'] ?? null;
        if ($supplierId !== null) {
            $supplier = DB::table('suppliers')
                ->where('id', $supplierId)
                ->where('owner_id', $owner->id)
                ->whereNull('deleted_at')
                ->first();
            if ($supplier === null) {
                return response()->json([
                    'message' => 'Supplier does not belong to this owner.',
                    'errors' => ['supplier_id' => ['Supplier does not belong to this owner.']],
                ], 422);
            }
            $supplierName ??= $supplier->name;
        } elseif ($supplierName !== null && trim($supplierName) !== '') {
            $supplierId = DB::table('suppliers')
                ->where('owner_id', $owner->id)
                ->whereNull('deleted_at')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($supplierName))])
                ->value('id');
        }
        if (! empty($validated['payment_account_id'])) {
            $paymentAccountExists = DB::table('payment_accounts')
                ->where('id', $validated['payment_account_id'])
                ->where('owner_id', $owner->id)
                ->exists();
            if (! $paymentAccountExists) {
                return response()->json([
                    'message' => 'Payment account does not belong to this owner.',
                    'errors' => ['payment_account_id' => ['Payment account does not belong to this owner.']],
                ], 422);
            }
        }

        try {
            $purchase = DB::transaction(function () use ($owner, $validated, $invoiceAmount, $paidAmount, $supplierId, $supplierName): OwnerPurchase {
                $attributes = [
                    'owner_id' => $owner->id,
                    'supplier_name' => $supplierName,
                    'invoice_no' => $validated['invoice_no'],
                    'invoice_date' => $validated['invoice_date'] ?? null,
                    'invoice_amount' => $invoiceAmount,
                    'paid_amount' => $paidAmount,
                    'due_amount' => round($invoiceAmount - $paidAmount, 2),
                    'items_json' => $validated['items'],
                ];
                if (Schema::hasColumn('owner_purchases', 'supplier_id')) {
                    $attributes['supplier_id'] = $supplierId;
                }
                if (Schema::hasColumn('owner_purchases', 'payment_account_id')) {
                    $attributes['payment_account_id'] = $validated['payment_account_id'] ?? null;
                }
                $purchase = OwnerPurchase::query()->create($attributes);

                // Dr Inventory-My (+ Purchase Difference on mismatch),
                // Cr Paid From / Accounts Payable, same transaction.
                $this->journal->postOwnerPurchase($purchase, [
                    'created_by' => (string) $owner->id,
                    'created_by_type' => 'owner',
                ]);

                return $purchase;
            });
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['payment_account_id' => [$e->getMessage()]],
            ], 422);
        }

        return response()->json(['data' => $this->purchasePayload($purchase->load('distributions'))], 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $purchase = $this->findOwnedPurchase($owner, $id);

        // A purchase with journal history cannot be deleted: the
        // inventory/AP entries would be orphaned. Reverse the journal
        // entry from Accounting instead (history stays visible).
        if (Schema::hasTable('journal_entries')) {
            $hasJournal = DB::table('journal_entries')
                ->where('owner_id', $owner->id)
                ->where(fn ($q) => $q
                    ->where(fn ($w) => $w->where('source_type', 'owner_purchase')->where('source_id', $purchase->id))
                    ->orWhere(fn ($w) => $w->where('source_type', 'distribution')->whereIn(
                        'source_id',
                        DB::table('owner_distributions')->where('owner_purchase_id', $purchase->id)->pluck('id')->all() ?: [''],
                    )))
                ->exists();
            if ($hasJournal) {
                return response()->json([
                    'code' => 'PURCHASE_HAS_JOURNAL',
                    'message' => 'This purchase has accounting entries and cannot be deleted. Reverse its journal entry from Accounting instead.',
                ], 422);
            }
        }

        $purchase->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function distribute(Request $request, string $id): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $purchase = $this->findOwnedPurchase($owner, $id);
        $validated = $request->validate($this->itemRules() + [
            'store_id' => ['required', 'string'],
        ], [], [
            'items.*.sale' => 'MRP',
        ]);

        $store = Store::query()->find($validated['store_id']);
        if ($store === null || (string) $store->owner_id !== (string) $owner->id) {
            abort(403, 'Store does not belong to this owner.');
        }

        // Remaining qty per item key = purchased - already distributed.
        $remaining = [];
        foreach ($purchase->items_json ?? [] as $item) {
            $key = $this->itemKey($item);
            $remaining[$key] = ($remaining[$key] ?? 0) + (float) ($item['qty'] ?? 0);
        }
        foreach (OwnerDistribution::query()->where('owner_purchase_id', $purchase->id)->get() as $distribution) {
            foreach ($distribution->items_json ?? [] as $item) {
                $key = $this->itemKey($item);
                $remaining[$key] = ($remaining[$key] ?? 0) - (float) ($item['qty'] ?? 0);
            }
        }

        foreach ($validated['items'] as $item) {
            $key = $this->itemKey($item);
            $qty = (float) ($item['qty'] ?? 0);
            if ($qty > ($remaining[$key] ?? 0) + 0.0001) {
                return response()->json([
                    'code' => 'DISTRIBUTION_EXCEEDS_PURCHASE',
                    'message' => 'Cannot distribute ' . $qty . ' of "' . ($item['productName'] ?? 'product') . '" — only ' . max($remaining[$key] ?? 0, 0) . ' remaining in owner inventory for invoice ' . $purchase->invoice_no . '.',
                ], 422);
            }
            $remaining[$key] -= $qty;
        }

        $distribution = DB::transaction(function () use ($owner, $purchase, $store, $validated): OwnerDistribution {
            $distribution = OwnerDistribution::query()->create([
                'owner_id' => $owner->id,
                'owner_purchase_id' => $purchase->id,
                'invoice_no' => $purchase->invoice_no,
                'store_id' => $store->id,
                'items_json' => $validated['items'],
                'status' => 'distributed',
            ]);

            // Dr Inventory-Store, Cr Inventory-My at item cost, same
            // transaction. Confirming the store purchase later posts
            // nothing (ApprovePurchase checks the distribution match).
            $this->journal->postDistribution($distribution, $store, [
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ]);

            return $distribution;
        });

        return response()->json(['data' => $this->distributionPayload($distribution->load('store'))], 201);
    }

    public function distributions(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);

        $distributions = OwnerDistribution::query()
            ->where('owner_id', $owner->id)
            ->when($request->query('store_id'), fn ($q, $storeId) => $q->where('store_id', $storeId))
            ->when($request->query('invoice_no'), fn ($q, $invoiceNo) => $q->where('invoice_no', $invoiceNo))
            ->with('store')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (OwnerDistribution $d) => $this->distributionPayload($d));

        return response()->json(['data' => $distributions]);
    }

    /**
     * Supplier Report (owner only): per supplier + period bucket — how many
     * products were taken, invoice amount, paid and due (pending).
     * Date used is invoice_date, falling back to created_at.
     *
     * Calendar filters mirror the Sell Report (all optional; invalid
     * values fail validation with 422):
     *   daily:   daily_mode=date|month|year with date / year+month / year
     *            (default month mode, current month, newest day first)
     *   monthly: year (default current year) + optional month 1-12
     *   yearly:  optional year (absent = all years) + optional month
     *            1-12 (that month grouped by year, e.g. "December 2025")
     * Rows are per supplier within each bucket (only buckets with
     * purchases, unlike the Sell Report's zero-filled store rows), and
     * the summary is summed from those same filtered rows, so totals
     * always follow the calendar filter + supplier selection.
     */
    public function supplierReport(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $validated = $request->validate([
            'period' => ['nullable', 'string', 'in:daily,monthly,yearly'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'daily_mode' => ['nullable', 'string', 'in:date,month,year'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $period = $validated['period'] ?? 'monthly';
        $supplierFilter = trim((string) ($validated['supplier'] ?? ''));
        $today = Carbon::today();
        $anchor = isset($validated['date']) ? Carbon::parse($validated['date']) : $today->copy();
        $filterYear = isset($validated['year']) ? (int) $validated['year'] : null;
        $filterMonth = isset($validated['month']) ? (int) $validated['month'] : null;
        $dailyMode = $validated['daily_mode'] ?? 'month';
        // Same as the Sell Report: a bare ?date= on the daily tab (no
        // daily_mode) means month-to-that-date. The frontend always
        // sends daily_mode explicitly.
        $legacyDailyAnchor = $period === 'daily'
            && ! isset($validated['daily_mode'])
            && isset($validated['date']);

        // Resolve the calendar filter into a purchase date range (or a
        // month-of-year constraint for yearly+month across all years)
        // and the effective filter echoed back to the frontend.
        $rangeStart = null;
        $rangeEnd = null;
        $monthConstraint = null;
        $effectiveYear = null;
        $effectiveMonth = null;
        $effectiveDate = null;

        if ($period === 'daily' && $dailyMode === 'date') {
            $day = isset($validated['date']) ? Carbon::parse($validated['date']) : $today->copy();
            $rangeStart = $day->copy()->startOfDay();
            $rangeEnd = $day->copy()->endOfDay();
            $effectiveDate = $day->format('Y-m-d');
            $effectiveYear = $day->year;
            $effectiveMonth = $day->month;
        } elseif ($period === 'daily' && $dailyMode === 'year') {
            $effectiveYear = $filterYear ?? (isset($validated['date']) ? $anchor->year : $today->year);
            $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
            $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
        } elseif ($period === 'daily') {
            // Month mode (default): purchases of the chosen month. A
            // bare legacy ?date= keeps month-to-that-date (see above).
            $effectiveYear = $filterYear ?? $anchor->year;
            $effectiveMonth = $filterMonth ?? $anchor->month;
            if ($legacyDailyAnchor) {
                $effectiveYear = $anchor->year;
                $effectiveMonth = $anchor->month;
                $rangeStart = $anchor->copy()->startOfMonth();
                $rangeEnd = $anchor->copy()->endOfDay();
                $effectiveDate = $anchor->format('Y-m-d');
            } else {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
            }
        } elseif ($period === 'monthly') {
            $effectiveYear = $filterYear ?? $anchor->year;
            $effectiveMonth = $filterMonth;
            if ($effectiveMonth !== null) {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
            } else {
                $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
                $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
            }
        } else {
            // Yearly: optional year (absent = all years) and optional
            // month. With a month, rows are that month's purchases
            // grouped by year (labelled e.g. "December 2025").
            $effectiveYear = $filterYear;
            $effectiveMonth = $filterMonth;
            if ($effectiveYear !== null && $effectiveMonth !== null) {
                $monthStart = Carbon::create($effectiveYear, $effectiveMonth, 1);
                $rangeStart = $monthStart->copy()->startOfMonth();
                $rangeEnd = $monthStart->copy()->endOfMonth();
            } elseif ($effectiveYear !== null) {
                $rangeStart = Carbon::create($effectiveYear, 1, 1)->startOfDay();
                $rangeEnd = Carbon::create($effectiveYear, 12, 31)->endOfDay();
            } elseif ($effectiveMonth !== null) {
                $monthConstraint = $effectiveMonth;
            }
        }

        $purchases = OwnerPurchase::query()
            ->where('owner_id', $owner->id)
            ->when($supplierFilter !== '', fn ($q) => $q->where('supplier_name', $supplierFilter))
            ->orderBy('created_at')
            ->get();

        // Years the year selects can offer: every year with a purchase
        // in the selected supplier scope (invoice_date, falling back to
        // created_at), plus the current year. The calendar filter does
        // not narrow this list.
        $availableYears = $purchases
            ->map(fn (OwnerPurchase $purchase): ?int => ($purchase->invoice_date ?? $purchase->created_at)?->year)
            ->filter()
            ->push($today->year)
            ->unique()
            ->sortDesc()
            ->values();

        $buckets = [];
        foreach ($purchases as $purchase) {
            $date = $purchase->invoice_date ?? $purchase->created_at;
            if ($date === null) {
                continue;
            }
            if ($rangeStart !== null && ($date->lt($rangeStart) || $date->gt($rangeEnd))) {
                continue;
            }
            if ($monthConstraint !== null && $date->month !== $monthConstraint) {
                continue;
            }
            [$bucket, $label] = match ($period) {
                'daily' => [$date->format('Y-m-d'), $date->format('d M Y')],
                'yearly' => $effectiveMonth !== null
                    ? [$date->format('Y'), $date->format('F Y')]
                    : [$date->format('Y'), $date->format('Y')],
                default => [$date->format('Y-m'), $date->format('F Y')],
            };
            $supplier = trim((string) $purchase->supplier_name) !== '' ? trim((string) $purchase->supplier_name) : 'Unknown Supplier';
            $key = $bucket . '|' . mb_strtolower($supplier);
            $buckets[$key] ??= [
                'label' => $label,
                'bucket' => $bucket,
                'supplier_name' => $supplier,
                'invoices' => 0,
                'total_products' => 0.0,
                'invoice_amount' => 0.0,
                'paid_amount' => 0.0,
                'due_amount' => 0.0,
            ];
            $qty = 0.0;
            foreach ($purchase->items_json ?? [] as $item) {
                $qty += (float) ($item['qty'] ?? 0);
            }
            $buckets[$key]['invoices']++;
            $buckets[$key]['total_products'] += $qty;
            $buckets[$key]['invoice_amount'] += (float) $purchase->invoice_amount;
            $buckets[$key]['paid_amount'] += (float) $purchase->paid_amount;
            $buckets[$key]['due_amount'] += (float) $purchase->due_amount;
        }

        // Newest period first; supplier name A-Z within a period.
        $rows = collect($buckets)
            ->sortBy([['bucket', 'desc'], ['supplier_name', 'asc']])
            ->values()
            ->map(fn (array $row): array => [
                'label' => $row['label'],
                'bucket' => $row['bucket'],
                'supplier_name' => $row['supplier_name'],
                'invoices' => $row['invoices'],
                'total_products' => $row['total_products'] == (int) $row['total_products'] ? (int) $row['total_products'] : $row['total_products'],
                'invoice_amount' => number_format($row['invoice_amount'], 2, '.', ''),
                'paid_amount' => number_format($row['paid_amount'], 2, '.', ''),
                'due_amount' => number_format($row['due_amount'], 2, '.', ''),
            ]);

        $summaryQty = (float) $rows->sum(fn (array $r): float => (float) $r['total_products']);

        return response()->json(['data' => [
            'period' => $period,
            'supplier' => $supplierFilter !== '' ? $supplierFilter : null,
            'filter' => [
                'daily_mode' => $period === 'daily' ? $dailyMode : null,
                'date' => $effectiveDate,
                'year' => $effectiveYear,
                'month' => $effectiveMonth,
            ],
            'available_years' => $availableYears,
            'summary' => [
                'total_invoices' => (int) $rows->sum('invoices'),
                'total_products' => $summaryQty == (int) $summaryQty ? (int) $summaryQty : $summaryQty,
                'total_invoice_amount' => number_format((float) $rows->sum(fn (array $r): float => (float) $r['invoice_amount']), 2, '.', ''),
                'total_paid_amount' => number_format((float) $rows->sum(fn (array $r): float => (float) $r['paid_amount']), 2, '.', ''),
                'total_due_amount' => number_format((float) $rows->sum(fn (array $r): float => (float) $r['due_amount']), 2, '.', ''),
            ],
            'rows' => $rows,
        ]]);
    }

    /** @return array<string,mixed> */
    private function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable'],
            'items.*.supplierName' => ['nullable', 'string', 'max:255'],
            'items.*.invNo' => ['nullable', 'string', 'max:255'],
            'items.*.invDate' => ['nullable', 'string', 'max:50'],
            'items.*.productName' => ['required', 'string', 'max:255'],
            'items.*.brand' => ['nullable', 'string', 'max:255'],
            'items.*.brand_id' => ['nullable', 'string', 'max:255'],
            'items.*.color' => ['nullable', 'string', 'max:255'],
            'items.*.imei' => ['nullable', 'string', 'max:255'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.sale' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** @param array<string,mixed> $item */
    private function itemKey(array $item): string
    {
        $imei = trim((string) ($item['imei'] ?? ''));
        if ($imei !== '') {
            return 'imei:' . $imei;
        }

        return 'name:' . mb_strtolower(trim((string) ($item['productName'] ?? ''))) . '|' . mb_strtolower(trim((string) ($item['color'] ?? '')));
    }

    private function authorizeOwner(Request $request): Owner
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        return $user;
    }

    private function findOwnedPurchase(Owner $owner, string $id): OwnerPurchase
    {
        return OwnerPurchase::query()
            ->where('owner_id', $owner->id)
            ->findOrFail($id);
    }

    /** @return array<string,mixed> */
    private function purchasePayload(OwnerPurchase $purchase): array
    {
        $total = 0.0;
        foreach ($purchase->items_json ?? [] as $item) {
            $total += (float) ($item['qty'] ?? 0);
        }
        $distributed = 0.0;
        foreach ($purchase->distributions ?? [] as $distribution) {
            foreach ($distribution->items_json ?? [] as $item) {
                $distributed += (float) ($item['qty'] ?? 0);
            }
        }

        return [
            'id' => $purchase->id,
            'supplier_id' => $purchase->supplier_id ?? null,
            'supplier_name' => $purchase->supplier_name,
            'payment_account_id' => $purchase->payment_account_id ?? null,
            'invoice_no' => $purchase->invoice_no,
            'invoice_date' => $purchase->invoice_date?->toDateString(),
            'invoice_amount' => number_format((float) $purchase->invoice_amount, 2, '.', ''),
            'paid_amount' => number_format((float) $purchase->paid_amount, 2, '.', ''),
            'due_amount' => number_format((float) $purchase->due_amount, 2, '.', ''),
            'items' => $purchase->items_json ?? [],
            'total_quantity' => $total,
            'distributed_quantity' => $distributed,
            'remaining_quantity' => max($total - $distributed, 0),
            'created_at' => $purchase->created_at?->toISOString(),
        ];
    }

    /** @return array<string,mixed> */
    private function distributionPayload(OwnerDistribution $distribution): array
    {
        return [
            'id' => $distribution->id,
            'owner_purchase_id' => $distribution->owner_purchase_id,
            'invoice_no' => $distribution->invoice_no,
            'store_id' => $distribution->store_id,
            'store_name' => $distribution->store?->name,
            'items' => $distribution->items_json ?? [],
            'status' => $distribution->status,
            'created_at' => $distribution->created_at?->toISOString(),
        ];
    }
}
