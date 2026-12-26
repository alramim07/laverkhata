<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Purchase\PurchaseState;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Purchase extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'supplier_name',
        'status',
        'expected_quantity',
        'received_quantity',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'expected_quantity' => 'integer',
            'received_quantity' => 'integer',
            'items_json' => 'array',
        ];
    }

    public function state(): PurchaseState
    {
        return PurchaseState::from($this->status);
    }
}
