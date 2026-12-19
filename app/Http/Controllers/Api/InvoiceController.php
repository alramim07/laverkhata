<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Sale\CreateInvoice;
use App\Domain\Pricing\VatMode;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class InvoiceController extends Controller
{
    public function __construct(private readonly CreateInvoice $createInvoice)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'customer_id' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'string'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'lines.*.serialized_unit_ids' => ['nullable', 'array'],
            'lines.*.serialized_unit_ids.*' => ['string'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'string', 'max:50'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'vat_mode' => ['nullable', 'string', 'in:inclusive,exclusive'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);

        try {
            $invoice = $this->createInvoice->execute(
                $validated['lines'],
                $validated['customer_id'] ?? null,
                $validated['payments'],
                isset($validated['discount']) ? (string) $validated['discount'] : null,
                VatMode::from($validated['vat_mode'] ?? 'exclusive'),
                [
                    'actor_role' => $request->user() instanceof Owner ? 'owner' : 'manager',
                    'allow_below_cost' => !($request->user() instanceof Owner), // managers can trigger owner approval
                ],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'net_amount' => $invoice->net_amount,
            'vat_amount' => $invoice->vat_amount,
            'total_amount' => $invoice->total_amount,
            'status' => $invoice->status,
        ]], 201);
    }

    private function resolveStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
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
}
