<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'sale_invoice_id',
        'product_id',
        'product_variant_id',
        'serialized_unit_id',
        'quantity',
        'unit_price',
        'net_amount',
        'vat_amount',
        'warranty_start_date',
        'warranty_end_date',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'warranty_start_date' => 'date',
            'warranty_end_date' => 'date',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function serializedUnit(): BelongsTo
    {
        return $this->belongsTo(SerializedUnit::class);
    }
}
