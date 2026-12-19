<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends TenantModel
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'owner_id',
        'store_id',
        'type',
        'message',
        'meta_json',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'meta_json' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
