<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class StockLedger extends Model
{
    use HasFactory;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'owner_id',
        'store_id',
        'product_id',
        'product_variant_id',
        'type',
        'quantity_delta',
        'unit_cost',
        'source_type',
        'source_id',
        'meta_json',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'meta_json' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new RuntimeException('Stock ledger rows are append-only.');
        });

        static::deleting(static function (): void {
            throw new RuntimeException('Stock ledger rows are append-only.');
        });
    }
}
