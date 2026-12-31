<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OwnerPurchase extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'supplier_id',
        'supplier_name',
        'payment_account_id',
        'invoice_no',
        'invoice_date',
        'invoice_amount',
        'paid_amount',
        'due_amount',
        'items_json',
    ];

    protected function casts(): array
    {
        return [
            'items_json' => 'array',
            'invoice_date' => 'date',
            'invoice_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'due_amount' => 'decimal:2',
        ];
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(OwnerDistribution::class);
    }
}
