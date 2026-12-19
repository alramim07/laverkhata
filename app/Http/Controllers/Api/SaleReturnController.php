<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Sale\ApproveReturn;
use App\Actions\Sale\RequestVoid;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class SaleReturnController extends Controller
{
    public function __construct(
        private readonly RequestVoid $requestVoid,
        private readonly ApproveReturn $approveReturn,
    ) {
    }

    public function void(Request $request, string $invoice): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:1000'],
            'classification' => ['required', 'string', 'in:sellable,damaged,quarantine,repair'],
        ]);

        $store = $this->resolveStore($request, $validated['store_id']);
        TenantContext::set($store);
        $model = SaleInvoice::query()->findOrFail($invoice);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        try {
            $return = $this->requestVoid->execute(
                $model,
                $validated['reason'],
                $validated['classification'],
                (string) $request->user()->getAuthIdentifier(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->payload($return)], 201);
    }

    public function approve(Request $request, string $saleReturn): JsonResponse
    {
        $validated = $request->validate(['store_id' => ['required', 'string']]);
        $store = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);
        $model = SaleReturn::query()->findOrFail($saleReturn);
        if ((string) $model->store_id !== (string) $store->id) {
            abort(404);
        }

        try {
            $return = $this->approveReturn->execute($model, (string) $request->user()->getAuthIdentifier());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->payload($return)]);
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

    private function resolveOwnedStore(Request $request, string $storeId): Store
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return $store;
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(SaleReturn $return): array
    {
        return [
            'id' => $return->id,
            'sale_invoice_id' => $return->sale_invoice_id,
            'type' => $return->type,
            'status' => $return->status,
            'reason' => $return->reason,
            'classification' => $return->classification,
            'refund_amount' => $return->refund_amount,
        ];
    }
}
