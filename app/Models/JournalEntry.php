<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One double-entry journal voucher. Plain Model (not TenantModel) for
 * the same reason as Account: entries may be company-level and reports
 * span stores. Always filter owner_id explicitly.
 *
 * Entries are never edited or deleted; a mistake is fixed with a
 * reversal entry (source_type=reversal) and the original is marked
 * status=reversed.
 */
class JournalEntry extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'entry_no',
        'entry_date',
        'source_type',
        'source_id',
        'narration',
        'status',
        'reversal_of_id',
        'created_by',
        'created_by_type',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_of_id');
    }
}
