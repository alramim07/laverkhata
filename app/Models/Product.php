<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends TenantModel
{
    use HasFactory;
    use HasUlids;
    use SoftDeletes;

    protected $fillable = [
        'owner_id',
        'store_id',
        'category_id',
        'brand_id',
        'name',
        'supplier_name',
        'purchase_price',
        'sale_price',
        'serialization_policy',
        'low_stock_threshold',
        'warranty_months',
        'deletion_remarks',
        'deleted_by_name',
        'deleted_by_role',
    ];

    protected function casts(): array
    {
        return [
            'warranty_months' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function serializedUnits(): HasMany
    {
        return $this->hasMany(SerializedUnit::class);
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    public function stockBalance(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StockBalance::class, 'product_id');
    }
}
