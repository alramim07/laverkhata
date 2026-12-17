<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DomainRecord extends Model
{
    use HasFactory;
    use HasUlids;

    protected $table = 'domains';

    protected $fillable = [
        'store_id',
        'owner_id',
        'host',
        'status',
    ];

    public static function resolveByHost(string $host): ?self
    {
        $normalized = strtolower(rtrim(trim($host), '.'));

        if ($normalized === '') {
            return null;
        }

        return static::query()
            ->where('host', $normalized)
            ->where('status', 'active')
            ->first();
    }
}
