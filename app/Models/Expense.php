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
        'amount',
        'receipt_ref',
        'submitted_by',
        'status',
        'approved_by',
        'rejection_reason',
    ];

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
