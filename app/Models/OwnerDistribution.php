<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OwnerDistribution extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'owner_purchase_id',
        'invoice_no',
        'store_id',
        'items_json',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'items_json' => 'array',
        ];
    }

    public function ownerPurchase(): BelongsTo
    {
        return $this->belongsTo(OwnerPurchase::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
