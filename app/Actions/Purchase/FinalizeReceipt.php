<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Owner;
use App\Models\Purchase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class FinalizeReceipt
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function handle(Owner $owner, Purchase $purchase): Purchase
    {
        if ($purchase->owner_id !== $owner->id) {
            throw new AuthorizationException('You may not finalize this purchase.');
        }

        return DB::transaction(function () use ($purchase): Purchase {
            $before = $purchase->status;
            $purchase->state()->assertCanTransitionTo(PurchaseState::Finalized);
            $purchase->update(['status' => PurchaseState::Finalized->value]);
            $this->auditLogger->record('purchase.finalized', 'purchase', $purchase->id, ['status' => $before], ['status' => $purchase->status]);

            return $purchase->fresh();
        });
    }
}
