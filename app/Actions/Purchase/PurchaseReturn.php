<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Actions\Stock\PostMovement;
use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Owner;
use App\Models\Product;
use App\Models\Purchase;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PurchaseReturn
{
    public function __construct(
        private readonly PostMovement $postMovement,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function handle(Owner $owner, Purchase $purchase, Product $product, int $quantity, string $reason): void
    {
        if ((string) $purchase->owner_id !== (string) $owner->id) {
            throw new AuthorizationException('You may not return this purchase.');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Reason is required.');
        }
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }
        if (! in_array($purchase->status, [PurchaseState::Finalized->value, PurchaseState::ReceivedAwaitingFinalConfirmation->value, PurchaseState::PartiallyReceived->value], true)) {
            throw new DomainException('Purchase is not in a returnable state.');
        }

        DB::transaction(function () use ($owner, $purchase, $product, $quantity, $reason): void {
            $this->postMovement->execute('return_out', $product, $quantity, 'purchase', $purchase->id, [
                'reason' => $reason,
                'returned_by' => $owner->id,
            ]);

            $this->auditLogger->record('purchase.returned', 'purchase', $purchase->id, ['status' => $purchase->status], [
                'status' => $purchase->status,
                'quantity' => $quantity,
                'product_id' => $product->id,
            ], $reason);
        });
    }
}
