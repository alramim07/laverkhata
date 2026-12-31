<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateContact;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Manager;
use App\Models\Owner;
use App\Models\Store;
use App\Models\Supplier;
use App\Support\ListPagination;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ContactController extends Controller
{
    public function __construct(private readonly CreateContact $contacts)
    {
    }

    /**
     * Paginated customer list with server-side aggregates.
     *
     * Query: store_id (required), page, per_page (default 25, max
     * 100), search (name / mobile / alternate mobile / address /
     * invoice number), mobile (exact, kept for lookup callers), sort
     * (default|name-asc|name-desc|total-asc|total-desc), and all=1
     * for the Print/PDF export, which returns every filtered customer
     * with uncapped invoice numbers.
     *
     * Totals are aggregate subqueries, never loaded invoice rows:
     * returned/void/cancelled invoices are excluded from quantity,
     * total, paid/due, purchases_count and the latest product, but
     * their numbers still appear in `invoices` (latest first, capped
     * at 20 per customer in paginated mode; `invoices_count` carries
     * the full count) so the invoice can still be opened.
     */
    public function customers(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Customer::class);
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);
        $ownerId = $store->owner_id;
        $excludedStatuses = ['returned', 'void', 'voided', 'cancelled'];

        $activeInvoices = static fn () => DB::table('sale_invoices')
            ->whereColumn('sale_invoices.customer_id', 'customers.id')
            ->where('sale_invoices.store_id', $store->id)
            ->where('sale_invoices.owner_id', $ownerId)
            ->whereNotIn('sale_invoices.status', $excludedStatuses);

        $query = Customer::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('customers.store_id', $store->id)
            ->where('customers.owner_id', $ownerId)
            ->select('customers.*')
            ->selectSub($activeInvoices()->selectRaw('count(*)'), 'agg_purchases_count')
            ->selectSub(
                DB::table('sale_invoices')
                    ->whereColumn('sale_invoices.customer_id', 'customers.id')
                    ->where('sale_invoices.store_id', $store->id)
                    ->where('sale_invoices.owner_id', $ownerId)
                    ->selectRaw('count(*)'),
                'agg_invoices_count',
            )
            ->selectSub($activeInvoices()->selectRaw('coalesce(sum(sale_invoices.total_amount), 0)'), 'agg_total_amount')
            ->selectSub(
                DB::table('sale_items')
                    ->join('sale_invoices', 'sale_invoices.id', '=', 'sale_items.sale_invoice_id')
                    ->whereColumn('sale_invoices.customer_id', 'customers.id')
                    ->where('sale_invoices.store_id', $store->id)
                    ->where('sale_invoices.owner_id', $ownerId)
                    ->whereNotIn('sale_invoices.status', $excludedStatuses)
                    ->selectRaw('coalesce(sum(sale_items.quantity), 0)'),
                'agg_quantity',
            )
            ->selectSub(
                DB::table('sales_payments')
                    ->join('sale_invoices', 'sale_invoices.id', '=', 'sales_payments.sale_invoice_id')
                    ->whereColumn('sale_invoices.customer_id', 'customers.id')
                    ->where('sale_invoices.store_id', $store->id)
                    ->where('sale_invoices.owner_id', $ownerId)
                    ->whereNotIn('sale_invoices.status', $excludedStatuses)
                    ->selectRaw('coalesce(sum(sales_payments.amount), 0)'),
                'agg_paid_amount',
            )
            ->selectSub(
                Schema::hasTable('customer_payments')
                    ? DB::table('customer_payments')
                        ->whereColumn('customer_payments.customer_id', 'customers.id')
                        ->where('customer_payments.owner_id', $ownerId)
                        ->selectRaw('coalesce(sum(customer_payments.amount), 0)')
                    : DB::raw('0'),
                'agg_due_payments_amount',
            )
            ->selectSub(
                DB::table('sale_items')
                    ->join('products', 'products.id', '=', 'sale_items.product_id')
                    ->whereNull('products.deleted_at')
                    ->where('sale_items.sale_invoice_id', static function ($q) use ($store, $ownerId, $excludedStatuses): void {
                        $q->select('id')
                            ->from('sale_invoices')
                            ->whereColumn('sale_invoices.customer_id', 'customers.id')
                            ->where('sale_invoices.store_id', $store->id)
                            ->where('sale_invoices.owner_id', $ownerId)
                            ->whereNotIn('sale_invoices.status', $excludedStatuses)
                            ->orderByDesc('sale_invoices.created_at')
                            ->orderByDesc('sale_invoices.id')
                            ->limit(1);
                    })
                    ->orderBy('sale_items.created_at')
                    ->orderBy('sale_items.id')
                    ->limit(1)
                    ->select('products.name'),
                'agg_latest_product_name',
            );

        $mobile = trim((string) $request->query('mobile', ''));
        if ($mobile !== '') {
            $query->where('customers.mobile', $mobile);
        }

        $search = ListPagination::searchTerm($request);
        if ($search !== '') {
            $pattern = ListPagination::likePattern($search);
            $query->where(static function ($q) use ($pattern, $store, $ownerId): void {
                $q->where('customers.name', 'like', $pattern)
                    ->orWhere('customers.mobile', 'like', $pattern)
                    ->orWhere('customers.alternate_mobile', 'like', $pattern)
                    ->orWhere('customers.address', 'like', $pattern)
                    ->orWhereExists(static function ($exists) use ($pattern, $store, $ownerId): void {
                        $exists->select(DB::raw(1))
                            ->from('sale_invoices')
                            ->whereColumn('sale_invoices.customer_id', 'customers.id')
                            ->where('sale_invoices.store_id', $store->id)
                            ->where('sale_invoices.owner_id', $ownerId)
                            ->where('sale_invoices.invoice_number', 'like', $pattern);
                    });
            });
        }

        $sorts = [
            'default' => ['customers.name', 'asc'],
            'name-asc' => ['customers.name', 'asc'],
            'name' => ['customers.name', 'asc'],
            'name-desc' => ['customers.name', 'desc'],
            '-name' => ['customers.name', 'desc'],
            'total-asc' => ['agg_total_amount', 'asc'],
            'total-desc' => ['agg_total_amount', 'desc'],
        ];
        $sort = $sorts[trim((string) $request->query('sort', 'default'))] ?? $sorts['default'];
        $query->orderBy($sort[0], $sort[1]);
        if ($sort[0] !== 'customers.name') {
            $query->orderBy('customers.name');
        }
        $query->orderBy('customers.id');

        $exportAll = $request->boolean('all');
        $total = (clone $query)->count();
        $page = $exportAll ? 1 : ListPagination::page($request);
        $perPage = $exportAll ? max(1, $total) : ListPagination::perPage($request);

        $customers = ($exportAll ? $query->get() : $query->forPage($page, $perPage)->get());

        // Invoice numbers for just this page (or the export set), one
        // query, latest first. Paginated mode caps each customer at
        // 20 numbers; the export keeps every number for printing.
        $invoicesByCustomer = [];
        if ($customers->isNotEmpty()) {
            $invoiceRows = DB::table('sale_invoices')
                ->where('store_id', $store->id)
                ->where('owner_id', $ownerId)
                ->whereIn('customer_id', $customers->pluck('id')->all())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(['id', 'customer_id', 'invoice_number']);
            foreach ($invoiceRows as $row) {
                $invoicesByCustomer[$row->customer_id][] = [
                    'id' => $row->id,
                    'invoice_number' => $row->invoice_number,
                ];
            }
        }

        $data = $customers->map(static function (Customer $customer) use ($invoicesByCustomer, $exportAll): array {
            $totalAmount = (float) ($customer->agg_total_amount ?? 0);
            $paidAmount = (float) ($customer->agg_paid_amount ?? 0);
            $duePaymentsAmount = (float) ($customer->agg_due_payments_amount ?? 0);
            $openingDue = (float) ($customer->opening_due ?? 0);
            $invoices = $invoicesByCustomer[$customer->id] ?? [];

            return [
                'id' => $customer->id,
                'store_id' => $customer->store_id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'alternate_mobile' => $customer->alternate_mobile,
                'address' => $customer->address,
                'status' => $customer->status,
                'product_name' => $customer->agg_latest_product_name,
                'quantity' => (int) ($customer->agg_quantity ?? 0),
                'total_amount' => number_format($totalAmount, 2, '.', ''),
                'opening_due' => number_format($openingDue, 2, '.', ''),
                'due_payments_amount' => number_format($duePaymentsAmount, 2, '.', ''),
                // Live due: opening due + invoice totals - invoice
                // payments - later due collections.
                'due_amount' => number_format(max(0, $openingDue + $totalAmount - $paidAmount - $duePaymentsAmount), 2, '.', ''),
                'purchases_count' => (int) ($customer->agg_purchases_count ?? 0),
                'invoices' => $exportAll ? $invoices : array_slice($invoices, 0, 20),
                'invoices_count' => (int) ($customer->agg_invoices_count ?? count($invoices)),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ListPagination::meta($total, $page, $perPage, $data->count()),
        ]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        $this->authorize('create', Customer::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'alternate_mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'date_of_birth' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'opening_due' => ['nullable', 'numeric', 'min:0'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $mobile = $this->nullableString($validated['mobile'] ?? null);
        if ($mobile !== null) {
            $matches = Customer::query()
                ->where('store_id', $store->id)
                ->where('mobile', $mobile)
                ->get(['id', 'name', 'mobile']);

            if ($matches->isNotEmpty()) {
                return response()->json([
                    'code' => 'CUSTOMER_DUPLICATE_MOBILE',
                    'message' => 'A customer with this mobile already exists in this store.',
                    'matches' => $matches->map(static fn (Customer $customer): array => [
                        'id' => $customer->id,
                        'name' => $customer->name,
                        'mobile' => $customer->mobile,
                    ])->values(),
                ], 409);
            }
        }

        /** @var Owner $owner */
        $owner = $this->resolveOwner($request);
        $customer = $this->contacts->customer($owner, $store, $validated);

        return response()->json(['data' => [
            'id' => $customer->id,
            'store_id' => $customer->store_id,
            'name' => $customer->name,
            'mobile' => $customer->mobile,
            'opening_due' => number_format((float) ($customer->opening_due ?? 0), 2, '.', ''),
        ]], 201);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Supplier::class);

        $user = $request->user();
        // Manager rows may have a null owner_id (older records): fall back to
        // the owner of the manager's store so the shared list still loads.
        $ownerId = $user instanceof Owner
            ? $user->id
            : ($user instanceof Manager
                ? ($user->owner_id ?? Store::query()->find($user->store_id)?->owner_id ?? abort(403))
                : abort(403));

        // Suppliers are shared owner-wide across all stores: no store filter,
        // and any store_id query param is ignored.
        $suppliers = Supplier::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('owner_id', $ownerId)
            ->orderBy('name')
            ->get()
            ->map(fn (Supplier $supplier): array => $this->supplierPayload($supplier))
            ->values();

        return response()->json(['data' => $suppliers]);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $this->authorize('create', Supplier::class);
        $validated = $request->validate([
            'store_id' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'alternate_mobile' => ['nullable', 'string', 'max:50'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
            'opening_due' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $store = null;
        if (! empty($validated['store_id'])) {
            $store = $this->resolveOwnedStore($request, $validated['store_id']);
            TenantContext::set($store);
        } elseif ($user instanceof Manager) {
            $store = Store::query()->find($user->store_id);
            if ($store === null) {
                abort(403);
            }
            TenantContext::set($store);
        } elseif (! $user instanceof Owner) {
            abort(403);
        }
        // Owner with no store_id: super admin creating an owner-wide supplier
        // with no store context ($store stays null).

        $owner = $user instanceof Owner
            ? $user
            : Owner::query()->findOrFail($store->owner_id);
        $supplier = $this->contacts->supplier($owner, $store, $validated);

        $payload = $this->supplierPayload($supplier);
        unset($payload['notes'], $payload['created_at']);

        return response()->json(['data' => $payload], 201);
    }

    public function destroySupplier(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        $supplier = Supplier::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('owner_id', $user->id)
            ->whereKey($id)
            ->first();
        if ($supplier === null) {
            abort(404);
        }

        $this->authorize('delete', $supplier);
        $supplier->delete();

        return response()->json(['data' => [
            'id' => $supplier->id,
            'deleted' => true,
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function supplierPayload(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'store_id' => $supplier->store_id,
            'name' => $supplier->name,
            'mobile' => $supplier->mobile,
            'alternate_mobile' => $supplier->alternate_mobile,
            'company_name' => $supplier->company_name,
            'address' => $supplier->address,
            'opening_due' => $supplier->opening_due,
            'notes' => $supplier->notes,
            'status' => $supplier->status,
            'created_at' => $supplier->created_at,
        ];
    }

    private function resolveOwner(Request $request): Owner
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }

        return $user;
    }

    private function resolveOwnedStore(Request $request, ?string $storeId = null): Store
    {
        $storeId = $storeId ?? (string) $request->query('store_id', $request->input('store_id', ''));
        abort_if($storeId === '', 422, 'store_id is required.');

        $user = $request->user();
        if ($user instanceof Owner) {
            $store = Store::query()->find($storeId);
            if ($store === null || $store->owner_id !== $user->id) {
                abort(403);
            }

            return $store;
        }

        $store = Store::query()->find($storeId);
        if ($store === null || (string) $user?->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
