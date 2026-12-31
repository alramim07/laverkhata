<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends TenantModel
{
    use HasFactory;
    use HasUlids;
    use SoftDeletes;

    protected $fillable = [
        'owner_id',
        'store_id',
        'name',
        'mobile',
        'alternate_mobile',
        'address',
        'date_of_birth',
        'notes',
        'opening_due',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
        ];
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SaleInvoice::class);
    }
}
