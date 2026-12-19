<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class StockAdjustment extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'product_id',
        'product_variant_id',
        'requested_by_id',
        'requested_by_type',
        'approved_by_id',
        'quantity_delta',
        'reason',
        'status',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'decimal:4',
            'approved_at' => 'datetime',
        ];
    }
}
