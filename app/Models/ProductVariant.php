<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends TenantModel
{
    use HasFactory;
    use HasUlids;
    use SoftDeletes;

    protected $fillable = [
        'owner_id',
        'store_id',
        'product_id',
        'name',
        'sku',
        'imei',
        'serial',
        'purchase_price',
        'sale_price',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
