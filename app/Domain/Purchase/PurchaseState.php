<?php

declare(strict_types=1);

namespace App\Domain\Purchase;

use DomainException;

enum PurchaseState: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case ApprovedAwaitingReceipt = 'approved_awaiting_receipt';
    case PartiallyReceived = 'partially_received';
    case ReceivedAwaitingFinalConfirmation = 'received_awaiting_final_confirmation';
    case Finalized = 'finalized';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowed(), true);
    }

    public function assertCanTransitionTo(self $next): void
    {
        if (! $this->canTransitionTo($next)) {
            throw new DomainException("Illegal purchase transition: {$this->value} -> {$next->value}");
        }
    }

    /**
     * @return array<int, self>
     */
    private function allowed(): array
    {
        return match ($this) {
            // A saved purchase is sent straight for owner approval, so the owner
            // can approve/reject it directly from Draft as well.
            self::Draft => [self::PendingApproval, self::ApprovedAwaitingReceipt, self::Rejected, self::Cancelled],
            self::PendingApproval => [self::ApprovedAwaitingReceipt, self::Rejected, self::Cancelled],
            self::ApprovedAwaitingReceipt => [self::PartiallyReceived, self::ReceivedAwaitingFinalConfirmation, self::Cancelled],
            self::PartiallyReceived => [self::PartiallyReceived, self::ReceivedAwaitingFinalConfirmation, self::Cancelled],
            self::ReceivedAwaitingFinalConfirmation => [self::Finalized, self::Rejected],
            self::Finalized, self::Rejected, self::Cancelled => [],
        };
    }
}
