<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarrantyClaim extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'warranty_id',
        'serialized_unit_id',
        'issue',
        'status',
        'recorded_by',
    ];

    public function warranty(): BelongsTo
    {
        return $this->belongsTo(Warranty::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(SerializedUnit::class, 'serialized_unit_id');
    }
}
