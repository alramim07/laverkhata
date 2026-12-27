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
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ContactController extends Controller
{
    public function __construct(private readonly CreateContact $contacts)
    {
    }

    public function customers(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Customer::class);
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $query = Customer::query()
            ->with(['invoices' => static function ($q): void {
                $q->latest()->with(['items.product', 'payments']);
            }])
            ->orderBy('name');
        $mobile = trim((string) $request->query('mobile', ''));
        if ($mobile !== '') {
            $query->where('mobile', $mobile);
        }

        $customers = $query->get()->map(static function (Customer $customer): array {
            // Returned/void/cancelled invoices never count in customer totals
            // (same rule as Sell Report); their numbers still appear in the
            // Invoice column below so the invoice can be opened.
            $activeInvoices = $customer->invoices->reject(
                static fn ($invoice): bool => in_array($invoice->status, ['returned', 'void', 'voided', 'cancelled'], true),
            );
            $latestInvoice = $activeInvoices->first();
            $quantity = (int) $activeInvoices->sum(
                static fn ($invoice): int => (int) $invoice->items->sum('quantity'),
            );
            $totalAmount = (float) $activeInvoices->sum('total_amount');
            $paidAmount = (float) $activeInvoices->sum(
                static fn ($invoice): float => (float) $invoice->payments->sum('amount'),
            );
            $dueAmount = max(0, $totalAmount - $paidAmount);

            return [
                'id' => $customer->id,
                'store_id' => $customer->store_id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'alternate_mobile' => $customer->alternate_mobile,
                'address' => $customer->address,
                'status' => $customer->status,
                'product_name' => $latestInvoice?->items->first()?->product?->name,
                'quantity' => $quantity,
                'total_amount' => number_format($totalAmount, 2, '.', ''),
                'due_amount' => number_format($dueAmount, 2, '.', ''),
                'purchases_count' => (int) $activeInvoices->count(), 
                // All invoices for this customer in the current store scope,
                // latest first (same eager-loaded, tenant-scoped collection
                // the aggregates above use). Additive field: existing
                // response keys are unchanged.
                'invoices' => $customer->invoices->map(static fn ($invoice): array => [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                ])->values()->all(),
            ];
        })->values();

        return response()->json(['data' => $customers]);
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
