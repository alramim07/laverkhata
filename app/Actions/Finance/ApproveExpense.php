<?php

declare(strict_types=1);

namespace App\Actions\Finance;

use App\Contracts\AuditLogger;
use App\Models\Expense;
use App\Models\Owner;
use App\Tenancy\TenantContext;
use InvalidArgumentException;

final class ApproveExpense
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function execute(Expense $expense, Owner $approver): Expense
    {
        if ($expense->store_id !== TenantContext::store()->id) {
            throw new InvalidArgumentException('Expense does not belong to the active store.');
        }
        if ($expense->status !== 'pending') {
            throw new InvalidArgumentException('Expense is not pending.');
        }
        if ((string) $expense->submitted_by === (string) $approver->getAuthIdentifier()) {
            throw new InvalidArgumentException('Cannot approve your own expense.');
        }

        $expense->status = 'approved';
        $expense->approved_by = $approver->getAuthIdentifier();
        $expense->save();

        $this->audit->record('expense.approved', 'expense', $expense->id, ['status' => 'pending'], [
            'status' => 'approved',
            'approved_by' => (string) $approver->getAuthIdentifier(),
        ]);

        return $expense;
    }

    public function reject(Expense $expense, Owner $approver, string $reason): Expense
    {
        if ($expense->store_id !== TenantContext::store()->id) {
            throw new InvalidArgumentException('Expense does not belong to the active store.');
        }
        if ($expense->status !== 'pending') {
            throw new InvalidArgumentException('Expense is not pending.');
        }
        if ((string) $expense->submitted_by === (string) $approver->getAuthIdentifier()) {
            throw new InvalidArgumentException('Cannot reject your own expense.');
        }

        $expense->status = 'rejected';
        $expense->approved_by = $approver->getAuthIdentifier();
        $expense->rejection_reason = $reason;
        $expense->save();

        $this->audit->record('expense.rejected', 'expense', $expense->id, ['status' => 'pending'], [
            'status' => 'rejected',
            'rejection_reason' => $reason,
        ]);

        return $expense;
    }
}
