<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class SalesPayment extends Model
{
    use HasFactory;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'owner_id',
        'store_id',
        'sale_invoice_id',
        'method',
        'payment_account_id',
        'amount',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new RuntimeException('Payment allocations are append-only.');
        });
        static::deleting(static function (): void {
            throw new RuntimeException('Payment allocations are append-only.');
        });
    }
}
