<?php

declare(strict_types=1);

namespace App\Actions\Purchase;

use App\Contracts\AuditLogger;
use App\Domain\Purchase\PurchaseState;
use App\Models\Owner;
use App\Models\Purchase;
use App\Models\Store;
use Illuminate\Auth\Access\AuthorizationException;

final class CreateDraft
{
    public function __construct(private readonly AuditLogger $auditLogger)
    {
    }

    /**
     * @param array<string,mixed> $data
     */
    public function handle(Owner $owner, Store $store, array $data): Purchase
    {
        if ($store->owner_id !== $owner->id) {
            throw new AuthorizationException('This store does not belong to the owner.');
        }

        $purchase = Purchase::query()->create([
            'owner_id' => $owner->id,
            'store_id' => $store->id,
            'supplier_name' => trim((string) $data['supplier_name']),
            'status' => PurchaseState::Draft->value,
            'expected_quantity' => (int) ($data['expected_quantity'] ?? 0),
            'received_quantity' => 0,
        ]);

        $this->auditLogger->record('purchase.created', 'purchase', $purchase->id, null, [
            'status' => $purchase->status,
            'expected_quantity' => $purchase->expected_quantity,
        ]);

        return $purchase;
    }
}
