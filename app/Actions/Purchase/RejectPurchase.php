<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Owner;
use App\Models\Purchase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class RejectPurchase
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function handle(Owner $owner, Purchase $purchase, string $reason): Purchase
    {
        if ($purchase->owner_id !== $owner->id) {
            throw new AuthorizationException('You may not reject this purchase.');
        }

        return DB::transaction(function () use ($purchase, $reason): Purchase {
            $before = $purchase->status;
            $purchase->state()->assertCanTransitionTo(PurchaseState::Rejected);
            $purchase->update([
                'status' => PurchaseState::Rejected->value,
                'rejection_reason' => $reason,
            ]);
            $this->auditLogger->record('purchase.rejected', 'purchase', $purchase->id, ['status' => $before], ['status' => $purchase->status, 'reason' => $reason]);

            return $purchase->fresh();
        });
    }
}
