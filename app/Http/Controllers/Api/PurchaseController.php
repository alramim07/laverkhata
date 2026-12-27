<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Purchase\ApprovePurchase;
use App\Actions\Purchase\CreateDraft;
use App\Actions\Purchase\FinalizeReceipt;
use App\Actions\Purchase\RecordReceiving;
use App\Actions\Purchase\RejectPurchase;
use App\Actions\Purchase\SubmitPurchase;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Purchase;
use App\Models\Store;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class PurchaseController extends Controller
{
    public function __construct(
        private readonly CreateDraft $createDraft,
        private readonly SubmitPurchase $submitPurchase,
        private readonly ApprovePurchase $approvePurchase,
        private readonly RejectPurchase $rejectPurchase,
        private readonly RecordReceiving $recordReceiving,
        private readonly FinalizeReceipt $finalizeReceipt,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $storeId = (string) $request->query('store_id', '');
        [$owner, $store] = $this->resolveOwnedStore($request, $storeId);
        TenantContext::set($store);

        $purchases = Purchase::query()
            ->where('store_id', $store->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Purchase $p) => $this->payload($p));

        return response()->json(['data' => $purchases]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $validated = $request->validate([
            'store_id' => ['required', 'string'],
            'supplier_name' => ['required', 'string', 'max:255'],
            'expected_quantity' => ['nullable', 'integer', 'min:0'],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'items' => ['nullable', 'array'],
            // Same brand rules as OwnerPurchaseController::itemRules(), so a
            // store purchase line can carry the brand the owner distributed.
            'items.*.brand' => ['nullable', 'string', 'max:255'],
            'items.*.brand_id' => ['nullable', 'string', 'max:255'],
        ]);

        [$owner, $store] = $this->resolveOwnedStore($request, $validated['store_id']);
        TenantContext::set($store);

        $purchase = $this->createDraft->handle($owner, $store, $validated);
        if (! empty($validated['invoice_no'])) {
            $purchase->invoice_no = $validated['invoice_no'];
        }
        // Persist the raw items, not $validated['items']: once items.*
        // rules exist, validated() keeps only the ruled sub-keys (brand /
        // brand_id) and would strip productName, qty, cost, etc. The array
        // shape and the brand fields were validated above.
        $items = $request->input('items');
        if (! empty($items)) {
            $purchase->items_json = $items;
        }
        if (! empty($validated['invoice_no']) || ! empty($items)) {
            $purchase->save();
        }

        return response()->json(['data' => $this->payload($purchase)], 201);
    }

    public function submit(Request $request, string $purchaseId): JsonResponse
    {
        $purchase = $this->findPurchase($purchaseId);
        $store = $this->resolveStoreForPurchase($request, $purchase);
        TenantContext::set($store);
        $this->assertActorCanManage($request);

        $updated = $this->runTransition(fn () => $this->submitPurchase->handle($purchase));

        return response()->json(['data' => $this->payload($updated)]);
    }

    public function approve(Request $request, string $purchaseId): JsonResponse
    {
        $purchase = $this->findPurchase($purchaseId);
        [$owner, $store] = $this->resolveOwnedStoreForPurchase($request, $purchase);
        TenantContext::set($store);

        $updated = $this->runTransition(fn () => $this->approvePurchase->handle($owner, $purchase));

        // Notify the store manager(s) that the purchase was approved.
        Notification::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => 'purchase_approved',
            'message' => 'Purchase '.($updated->invoice_no ?: $updated->id)." approved by Super Admin for {$store->name}. Products added to stock.",
            'meta_json' => ['audience' => 'manager', 'purchase_id' => $updated->id, 'invoice_no' => $updated->invoice_no],
        ]);

        return response()->json(['data' => $this->payload($updated)]); 
    }

    public function reject(Request $request, string $purchaseId): JsonResponse
    {
        $purchase = $this->findPurchase($purchaseId);
        [$owner, $store] = $this->resolveOwnedStoreForPurchase($request, $purchase);
        TenantContext::set($store);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $reason = trim((string) ($validated['reason'] ?? '')) !== '' ? trim((string) $validated['reason']) : 'Rejected by Super Admin';

        $updated = $this->runTransition(fn () => $this->rejectPurchase->handle($owner, $purchase, $reason));

        // Notify the store manager(s) that the purchase was rejected.
        Notification::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'type' => 'purchase_rejected',
            'message' => 'Purchase '.($updated->invoice_no ?: $updated->id)." rejected by Super Admin for {$store->name}. Remarks: {$reason}",
            'meta_json' => ['audience' => 'manager', 'purchase_id' => $updated->id, 'invoice_no' => $updated->invoice_no, 'reason' => $reason],
        ]);

        return response()->json(['data' => $this->payload($updated)]); 
    }

    public function receive(Request $request, string $purchaseId): JsonResponse
    {
        $purchase = $this->findPurchase($purchaseId);
        $store = $this->resolveStoreForPurchase($request, $purchase);
        TenantContext::set($store);
        $this->assertActorCanManage($request);
        $validated = $request->validate(['received_quantity' => ['required', 'integer', 'min:0']]);

        $updated = $this->runTransition(fn () => $this->recordReceiving->handle($purchase, (int) $validated['received_quantity']));

        return response()->json(['data' => $this->payload($updated)]);
    }

    public function finalize(Request $request, string $purchaseId): JsonResponse
    {
        $purchase = $this->findPurchase($purchaseId);
        [$owner, $store] = $this->resolveOwnedStoreForPurchase($request, $purchase);
        TenantContext::set($store);

        $updated = $this->runTransition(fn () => $this->finalizeReceipt->handle($owner, $purchase));

        return response()->json(['data' => $this->payload($updated)]);
    }

    /**
     * Route-model binding runs before TenantContext is set, and TenantScope
     * fails closed without it, so implicit binding always 404s. Load the
     * purchase without the tenant scope here; the resolve*StoreForPurchase
     * checks below still enforce ownership before anything is changed.
     */
    private function findPurchase(string $purchaseId): Purchase
    {
        return Purchase::query()
            ->withoutGlobalScope(TenantScope::class)
            ->findOrFail($purchaseId);
    }

    private function runTransition(callable $callback): Purchase
    {
        try {
            /** @var Purchase $purchase */
            $purchase = $callback();

            return $purchase;
        } catch (DomainException|InvalidArgumentException $e) {
            abort(response()->json([
                'code' => 'INVALID_PURCHASE_TRANSITION',
                'message' => $e->getMessage(),
            ], 409));
        }
    }

    private function assertActorCanManage(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof Owner && $user?->store_id === null) {
            abort(403);
        }
    }

    private function authorizeOwner(Request $request): void
    {
        if (! $request->user() instanceof Owner) {
            abort(403);
        }
    }

    /**
     * @return array{0:Owner,1:Store}
     */
    private function resolveOwnedStore(Request $request, string $storeId): array
    {
        $user = $request->user();
        if (! $user instanceof Owner) {
            abort(403);
        }
        $store = Store::query()->find($storeId);
        if ($store === null || $store->owner_id !== $user->id) {
            abort(403);
        }

        return [$user, $store];
    }

    /**
     * @return array{0:Owner,1:Store}
     */
    private function resolveOwnedStoreForPurchase(Request $request, Purchase $purchase): array
    {
        $storeId = (string) $request->query('store_id', $request->input('store_id', ''));
        [$owner, $store] = $this->resolveOwnedStore($request, $storeId !== '' ? $storeId : $purchase->store_id);
        if ((string) $purchase->store_id !== (string) $store->id) {
            abort(404);
        }

        return [$owner, $store];
    }

    private function resolveStoreForPurchase(Request $request, Purchase $purchase): Store
    {
        $storeId = (string) $request->query('store_id', $request->input('store_id', $purchase->store_id));
        $user = $request->user();
        $store = Store::query()->find($storeId);
        if ($store === null) {
            abort(404);
        }
        if ($user instanceof Owner) {
            if ($store->owner_id !== $user->id || (string) $purchase->store_id !== (string) $store->id) {
                abort(403);
            }

            return $store;
        }

        if ((string) $user?->store_id !== (string) $store->id || (string) $purchase->store_id !== (string) $store->id) {
            abort(403);
        }

        return $store;
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(Purchase $purchase): array
    {
        return [
            'id' => $purchase->id,
            'invoice_no' => $purchase->invoice_no,
            'store_id' => $purchase->store_id,
            'supplier_name' => $purchase->supplier_name,
            'status' => $purchase->status,
            'expected_quantity' => $purchase->expected_quantity,
            'received_quantity' => $purchase->received_quantity,
            'rejection_reason' => $purchase->rejection_reason,
            'items' => $purchase->items_json ?? [],
        ];
    }
}
