<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Owner;
use App\Models\Purchase;
use App\Models\Store;
use App\Services\JournalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class ApprovePurchase
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ReceivePurchaseStock $receivePurchaseStock,
        private readonly JournalService $journal,
    ) {
    }

    public function handle(Owner $owner, Purchase $purchase): Purchase
    {
        if ($purchase->owner_id !== $owner->id) {
            throw new AuthorizationException('You may not approve this purchase.');
        }

        return DB::transaction(function () use ($owner, $purchase): Purchase {
            $before = $purchase->status;
            $purchase->state()->assertCanTransitionTo(PurchaseState::ApprovedAwaitingReceipt);
            $purchase->update(['status' => PurchaseState::ApprovedAwaitingReceipt->value]);

            // Confirming puts the products into that store's stock list.
            $store = Store::query()->where('owner_id', $owner->id)->findOrFail($purchase->store_id);
            $received = $this->receivePurchaseStock->handle($owner, $store, $purchase);

            // Journal, same transaction: a purchase matching an owner
            // distribution posts nothing here (the distribution entry
            // already moved inventory value); a direct store purchase
            // posts Dr Inventory-Store / Cr Accounts Payable.
            $this->journal->postStorePurchaseApproved($purchase, $store, [
                'created_by' => (string) $owner->id,
                'created_by_type' => 'owner',
            ]);

            $this->auditLogger->record('purchase.approved', 'purchase', $purchase->id, ['status' => $before], [
                'status' => $purchase->status,
                'store_id' => $store->id,
                'products_created' => $received['products'],
                'quantity_received' => $received['quantity'],
            ]);

            return $purchase->fresh();
        });
    }
}
