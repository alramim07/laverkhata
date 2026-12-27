<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\SaleItem;
use App\Models\SerializedUnit;
use App\Models\Store;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class WarrantyController extends Controller
{
    public function storeClaim(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'serialized_unit_id' => ['required', 'string'],
            'issue' => ['required', 'string', 'max:1000'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $unit = SerializedUnit::query()->whereKey($validated['serialized_unit_id'])->first();
        if ($unit === null || (string) $unit->store_id !== (string) $store->id) {
            abort(404);
        }
        if ($unit->status !== 'sold') {
            abort(422, 'Unit must be sold to claim warranty.');
        }

        $warranty = Warranty::query()->where('serialized_unit_id', $unit->id)->first();
        if ($warranty === null) {
            abort(404, 'No warranty found for this unit.');
        }
        if ($warranty->status !== 'available') {
            abort(409, 'Warranty is not available for claim.');
        }
        if (now()->toDateString() > $warranty->end_date) {
            abort(409, 'Warranty has expired.');
        }

        $claim = WarrantyClaim::query()->create([
            'owner_id' => $store->owner_id,
            'store_id' => $store->id,
            'warranty_id' => $warranty->id,
            'serialized_unit_id' => $unit->id,
            'issue' => $validated['issue'],
            'status' => 'open',
            'recorded_by' => (string) $request->user()->getAuthIdentifier(),
        ]);

        $warranty->status = 'claimed';
        $warranty->save();

        return response()->json(['data' => $this->payload($claim)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $store = $this->resolveStore($request, (string) $request->query('store_id', ''));
        TenantContext::set($store);

        $claims = WarrantyClaim::query()
            ->where('store_id', $store->id)
            ->with('warranty')
            ->latest()
            ->paginate(50);

        return response()->json(['data' => $claims->items()]);
    }

    public function warranties(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'in:available,unavailable,Available,Unavailable'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        $today = now()->toDateString();
        $search = trim((string) ($validated['search'] ?? ''));
        $status = isset($validated['status']) ? strtolower((string) $validated['status']) : null;

        $query = SaleItem::query()
            ->where('store_id', $store->id)
            // Returned/void/cancelled invoices carry no live warranty.
            ->whereHas('invoice', static function ($invoiceQuery): void {
                $invoiceQuery->whereNotIn('status', ['returned', 'void', 'voided', 'cancelled']);
            })
            ->whereNotNull('warranty_end_date')
            ->with(['product', 'serializedUnit', 'invoice.customer'])
            ->latest('created_at');

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like): void {
                $q->whereHas('invoice', function ($invoiceQuery) use ($like): void {
                    $invoiceQuery->where('invoice_number', 'like', $like);
                })
                    ->orWhereHas('product', function ($productQuery) use ($like): void {
                        $productQuery->where('name', 'like', $like);
                    })
                    ->orWhereHas('serializedUnit', function ($unitQuery) use ($like): void {
                        $unitQuery->where('imei', 'like', $like)
                            ->orWhere('serial', 'like', $like);
                    })
                    ->orWhereHas('invoice.customer', function ($customerQuery) use ($like): void {
                        $customerQuery->where('name', 'like', $like)
                            ->orWhere('mobile', 'like', $like);
                    });
            });
        }

        if ($status === 'available') {
            $query->whereDate('warranty_end_date', '>=', $today);
        } elseif ($status === 'unavailable') {
            $query->whereDate('warranty_end_date', '<', $today);
        }

        $items = $query->get();

        $warrantiesByKey = Warranty::query()
            ->where('store_id', $store->id)
            ->get()
            ->keyBy(fn (Warranty $warranty): string => (string) $warranty->sale_invoice_id.'|'.(string) ($warranty->serialized_unit_id ?? ''));

        $data = $items->map(function (SaleItem $item) use ($warrantiesByKey, $today): array {
            $invoice = $item->invoice;
            $customer = $invoice?->customer;
            $unit = $item->serializedUnit;
            $warranty = $item->serialized_unit_id !== null
                ? $warrantiesByKey->get((string) $item->sale_invoice_id.'|'.(string) $item->serialized_unit_id)
                : null;

            $startDate = $item->warranty_start_date;
            $endDate = $item->warranty_end_date;
            $endDateString = $endDate !== null ? $endDate->format('Y-m-d') : null;
            $available = $endDateString !== null && $endDateString >= $today;

            $months = $warranty?->months;
            if ($months === null && $startDate !== null && $endDate !== null) {
                $months = (int) $startDate->diffInMonths($endDate);
            }

            return [
                'id' => $item->id,
                'warranty_id' => $warranty?->id,
                'product_name' => $item->product?->name,
                'imei' => $unit?->imei ?: $unit?->serial,
                'serial' => $unit?->serial,
                'customer_name' => $customer?->name,
                'customer_mobile' => $customer?->mobile,
                'invoice_number' => $invoice?->invoice_number,
                'receipt_no' => $invoice?->invoice_number,
                'sale_invoice_id' => $item->sale_invoice_id,
                'store_id' => $item->store_id,
                'sale_date' => $invoice?->created_at?->format('Y-m-d') ?? $item->created_at?->format('Y-m-d'),
                'warranty_start_date' => $startDate !== null ? $startDate->format('Y-m-d') : null,
                'warranty_end_date' => $endDateString,
                'warranty_months' => $months !== null ? (int) $months : null,
                'warranty_status' => $warranty?->status,
                'claim_status' => $warranty?->status,
                'status' => $available ? 'Available' : 'Unavailable',
                'status_key' => $available ? 'available' : 'unavailable',
                'quantity' => (int) $item->quantity,
            ];
        })->values();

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

    /**
     * @return array<string,mixed>
     */
    private function payload(WarrantyClaim $claim): array
    {
        return [
            'id' => $claim->id,
            'warranty_id' => $claim->warranty_id,
            'serialized_unit_id' => $claim->serialized_unit_id,
            'issue' => $claim->issue,
            'status' => $claim->status,
        ];
    }
}
