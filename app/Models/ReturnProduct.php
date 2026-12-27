<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Plain model (not tenant-scoped): owner views returns across all stores.
class ReturnProduct extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id', 'store_id', 'sale_invoice_id', 'invoice_number',
        'product_id', 'product_name', 'imei', 'quantity', 'amount',
        'reason', 'remarks', 'action', 'deleted_by_name', 'deleted_by_role', 'returned_at',
    ];

    protected $casts = ['returned_at' => 'datetime'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id');
    }
}
