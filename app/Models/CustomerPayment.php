<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Customer due collection (separate from sales_payments at invoice time). */
class CustomerPayment extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'customer_id',
        'sale_invoice_id',
        'payment_account_id',
        'journal_entry_id',
        'amount',
        'method',
        'payment_date',
        'allocations_json',
        'created_by',
        'created_by_type',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'allocations_json' => 'array',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
