<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\CreateContact;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Owner;
use App\Models\Store;
use App\Models\Supplier;
use App\Tenancy\TenantContext;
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

        $query = Customer::query()->orderBy('name');
        $mobile = trim((string) $request->query('mobile', ''));
        if ($mobile !== '') {
            $query->where('mobile', $mobile);
        }

        $customers = $query->get()->map(static fn (Customer $customer): array => [
            'id' => $customer->id,
            'store_id' => $customer->store_id,
            'name' => $customer->name,
            'mobile' => $customer->mobile,
            'alternate_mobile' => $customer->alternate_mobile,
            'status' => $customer->status,
        ])->values();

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
        $store = $this->resolveOwnedStore($request);
        TenantContext::set($store);

        $suppliers = Supplier::query()
            ->orderBy('name')
            ->get()
            ->map(static fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'store_id' => $supplier->store_id,
                'name' => $supplier->name,
                'mobile' => $supplier->mobile,
                'company_name' => $supplier->company_name,
                'opening_due' => $supplier->opening_due,
                'status' => $supplier->status,
            ])->values();

        return response()->json(['data' => $suppliers]);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $this->authorize('create', Supplier::class);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'alternate_mobile' => ['nullable', 'string', 'max:50'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'opening_due' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        /** @var Owner $owner */
        $owner = $this->resolveOwner($request);
        $supplier = $this->contacts->supplier($owner, $store, $validated);

        return response()->json(['data' => [
            'id' => $supplier->id,
            'store_id' => $supplier->store_id,
            'name' => $supplier->name,
            'mobile' => $supplier->mobile,
            'opening_due' => $supplier->opening_due,
        ]], 201);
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
