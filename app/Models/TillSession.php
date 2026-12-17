<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class TillSession extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'user_type',
        'user_id',
        'cart_json',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'cart_json' => 'array',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): MorphTo
    {
        return $this->morphTo();
    }
}
