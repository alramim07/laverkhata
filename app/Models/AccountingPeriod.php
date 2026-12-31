<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class AccountingPeriod extends Model
{
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'year',
        'month',
        'status',
        'locked_by',
        'locked_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'locked_at' => 'datetime',
        ];
    }
}
