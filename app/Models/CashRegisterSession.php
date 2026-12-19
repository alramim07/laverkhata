<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use RuntimeException;

class CashRegisterSession extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'opened_by',
        'closed_by',
        'opening_cash',
        'expected_cash',
        'actual_cash',
        'difference',
        'explanation',
        'status',
        'closed_at',
    ];

    protected static function booted(): void
    {
        static::updating(static function (CashRegisterSession $session): void {
            if ($session->getOriginal('status') === 'closed') {
                throw new RuntimeException('Closed cash sessions are immutable.');
            }
        });
        static::deleting(static function (CashRegisterSession $session): void {
            if ($session->status === 'closed') {
                throw new RuntimeException('Closed cash sessions cannot be deleted.');
            }
        });
    }
}
