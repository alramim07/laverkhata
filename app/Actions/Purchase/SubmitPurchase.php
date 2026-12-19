<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Purchase;
use Illuminate\Support\Facades\DB;

final class SubmitPurchase
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    public function handle(Purchase $purchase): Purchase
    {
        return DB::transaction(function () use ($purchase): Purchase {
            $before = $purchase->status;
            $purchase->state()->assertCanTransitionTo(PurchaseState::PendingApproval);
            $purchase->update(['status' => PurchaseState::PendingApproval->value]);
            $this->auditLogger->record('purchase.submitted', 'purchase', $purchase->id, ['status' => $before], ['status' => $purchase->status]);

            return $purchase->fresh();
        });
    }
}
