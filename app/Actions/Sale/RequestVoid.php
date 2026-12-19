<?php

declare(strict_types=1);

namespace App\Actions\Sale;

use App\Contracts\AuditLogger;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Tenancy\TenantContext;
use InvalidArgumentException;

final class RequestVoid
{
    private const CLASSIFICATIONS = ['sellable', 'damaged', 'quarantine', 'repair'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function execute(SaleInvoice $invoice, string $reason, string $classification, ?string $actorId = null): SaleReturn
    {
        if (! in_array($classification, self::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException('Unknown return classification.');
        }
        if ((string) $invoice->store_id !== (string) TenantContext::store()->id) {
            throw new InvalidArgumentException('Invoice does not belong to the active store.');
        }

        $return = SaleReturn::query()->create([
            'owner_id' => $invoice->owner_id,
            'store_id' => $invoice->store_id,
            'sale_invoice_id' => $invoice->id,
            'type' => 'void',
            'status' => 'pending',
            'reason' => $reason,
            'classification' => $classification,
            'refund_amount' => $invoice->total_amount,
            'requested_by' => $actorId,
        ]);

        $this->audit->record('sale.return_requested', 'sale_return', $return->id, null, [
            'sale_invoice_id' => $invoice->id,
            'type' => 'void',
            'classification' => $classification,
        ]);

        return $return;
    }
}
