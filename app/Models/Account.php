<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chart-of-accounts row. Deliberately NOT a TenantModel: company-level
 * accounts have store_id = null and accounting reports span stores, so
 * the store-exact TenantScope would hide them. Every query must filter
 * owner_id explicitly (JournalService / AccountingController do).
 */
class Account extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'code',
        'name',
        'type',
        'parent_id',
        'is_system',
        'is_active',
        'payment_account_id',
        'system_key',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
