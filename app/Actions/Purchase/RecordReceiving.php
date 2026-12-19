<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Purchase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class RecordReceiving
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function handle(Purchase $purchase, int $receivedQuantity): Purchase
    {
        if ($receivedQuantity < 0) {
            throw new InvalidArgumentException('Received quantity cannot be negative.');
        }

        return DB::transaction(function () use ($purchase, $receivedQuantity): Purchase {
            $before = [
                'status' => $purchase->status,
                'received_quantity' => $purchase->received_quantity,
            ];

            $next = $receivedQuantity >= $purchase->expected_quantity
                ? PurchaseState::ReceivedAwaitingFinalConfirmation
                : PurchaseState::PartiallyReceived;

            $purchase->state()->assertCanTransitionTo($next);
            $purchase->update([
                'status' => $next->value,
                'received_quantity' => $receivedQuantity,
            ]);

            $this->auditLogger->record('purchase.received', 'purchase', $purchase->id, $before, [
                'status' => $purchase->status,
                'received_quantity' => $purchase->received_quantity,
            ]);

            return $purchase->fresh();
        });
    }
}
