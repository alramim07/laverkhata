<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use RuntimeException;

class Expense extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'category',
        'cause',
        'amount',
        'payment_account_id',
        'expense_date',
        'receipt_ref',
        'submitted_by',
        'created_by',
        'created_by_type',
        'status',
        'approved_by',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (Expense $expense): void {
            if (in_array($expense->getOriginal('status'), ['approved', 'rejected'], true)) {
                throw new RuntimeException('Approved/rejected expenses are immutable.');
            }
        });
        static::deleting(static function (Expense $expense): void {
            if (in_array($expense->status, ['approved', 'rejected'], true)) {
                throw new RuntimeException('Approved/rejected expenses cannot be deleted.');
            }
        });
    }
}
